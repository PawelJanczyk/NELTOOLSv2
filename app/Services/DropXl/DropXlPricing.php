<?php

namespace App\Services\DropXl;

use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\PriceCalculator;

/**
 * Ceny i filtry DropXL.
 *
 * Narzut to NIE marża: narzut liczony od kosztu, marża od ceny sprzedaży.
 *   koszt brutto  = B2B netto × (1 + VAT)
 *   cena          = koszt brutto × (1 + narzut)            (tryb markup_b2b)
 *                 = cena sklepowa DropXL × (1 + korekta)   (tryb vs_webshop)
 *   → zaokrąglenie handlowe
 *   zarobek netto = cena / (1 + VAT) − B2B netto
 *   marża         = zarobek netto / (cena / (1 + VAT))
 */
class DropXlPricing
{
    public function __construct(private readonly PriceCalculator $calculator)
    {
    }

    /**
     * @return array{cost_gross: float, price: float, profit_net: float, margin_percent: float, markup_used: ?float}
     */
    public function quote(float $b2bNet, ?float $webshopPrice, DropxlSetting $s, ?float $categoryMarkup = null): array
    {
        $vat = 1 + $s->vat_percent / 100;
        $costGross = $b2bNet * $vat;
        $markup = null;

        if ($s->price_mode === 'vs_webshop' && $webshopPrice !== null && $webshopPrice > 0) {
            $raw = $webshopPrice * (1 + $s->webshop_correction_percent / 100);
        } else {
            $markup = $categoryMarkup ?? $s->markup_percent;
            $raw = $costGross * (1 + $markup / 100);
        }

        $price = $this->calculator->applyRounding(max(0.0, $raw), $s->rounding_mode);
        $priceNet = $price / $vat;
        $profit = $priceNet - $b2bNet;

        return [
            'cost_gross' => round($costGross, 2),
            'price' => $price,
            'profit_net' => round($profit, 2),
            'margin_percent' => $priceNet > 0 ? round($profit / $priceNet * 100, 1) : 0.0,
            'markup_used' => $markup,
        ];
    }

    /** @var array<string, array{markup: ?float, fixed: ?float}>|null */
    private ?array $productRules = null;

    /** Reguły cen pojedynczych produktów (SKU => narzut / stała cena). */
    public function productRules(bool $fresh = false): array
    {
        if ($this->productRules === null || $fresh) {
            $this->productRules = [];
            foreach (\App\Models\DropxlPriceRule::all() as $r) {
                $this->productRules[$r->sku] = ['markup' => $r->markup_percent, 'fixed' => $r->fixed_price];
            }
        }

        return $this->productRules;
    }

    /**
     * Cena produktu z pierwszeństwem: stała cena produktu > narzut produktu > narzut kategorii > ustawienie ogólne.
     */
    public function quoteFor(string $sku, ?string $categoryPath, float $b2bNet, ?float $webshopPrice, DropxlSetting $s, array $overrides): array
    {
        $rule = $this->productRules()[$sku] ?? null;
        if ($rule !== null && $rule['fixed'] !== null && $rule['fixed'] > 0) {
            $vat = 1 + $s->vat_percent / 100;
            $price = round($rule['fixed'], 2);
            $profit = $price / $vat - $b2bNet;

            return ['cost_gross' => round($b2bNet * $vat, 2), 'price' => $price, 'profit_net' => round($profit, 2),
                'margin_percent' => $price > 0 ? round($profit / ($price / $vat) * 100, 1) : 0.0, 'markup_used' => null, 'rule' => 'fixed'];
        }
        if ($rule !== null && $rule['markup'] !== null) {
            // własny narzut produktu zawsze liczony od ceny zakupu (niezależnie od trybu ogólnego)
            $markupOnly = clone $s;
            $markupOnly->price_mode = 'markup_b2b';

            return $this->quote($b2bNet, $webshopPrice, $markupOnly, $rule['markup']) + ['rule' => 'markup'];
        }

        return $this->quote($b2bNet, $webshopPrice, $s, $this->markupForPath((string) $categoryPath, $overrides)) + ['rule' => null];
    }

    /**
     * Narzut dla ścieżki kategorii: najbardziej szczegółowa wybrana kategoria-przodek z ustawionym narzutem.
     *
     * @param array<string, float> $overrides  ścieżka => narzut
     */
    public function markupForPath(string $categoryPath, array $overrides): ?float
    {
        $best = null;
        $bestLen = -1;
        foreach ($overrides as $path => $markup) {
            if (($categoryPath === $path || str_starts_with($categoryPath, $path.' > ')) && strlen($path) > $bestLen) {
                $best = $markup;
                $bestLen = strlen($path);
            }
        }

        return $best;
    }

    /** @return array<string, float> */
    public function categoryOverrides(): array
    {
        // także kategorie odznaczone — ich narzut dalej obowiązuje już zaimportowane produkty
        return DropxlCategory::whereNotNull('markup_percent')
            ->pluck('markup_percent', 'path')->map(fn ($v) => (float) $v)->all();
    }

    /**
     * Produkty z lokalnej kopii katalogu po filtrach, z wyliczoną ceną.
     * Zwraca też, ile produktów odpadło na którym filtrze (do wyjaśnienia na ekranie).
     *
     * @return array{items: array<int, array<string, mixed>>, excluded: array<string, int>, total: int}
     */
    public function candidates(?DropxlSetting $s = null): array
    {
        $s ??= DropxlSetting::current();
        $overrides = $this->categoryOverrides();
        $excluded = ['stock' => 0, 'pallet' => 0, 'packages' => 0, 'no_price' => 0, 'price_range' => 0, 'min_profit' => 0, 'category_limit' => 0];
        $items = [];
        $total = 0;

        DropxlProduct::query()
            ->select(['id', 'sku', 'ean', 'title', 'category_path', 'stock', 'b2b_price', 'webshop_price', 'parcel_or_pallet', 'packages', 'images'])
            ->orderBy('id')
            ->chunk(2000, function ($chunk) use (&$items, &$excluded, &$total, $s, $overrides): void {
                foreach ($chunk as $p) {
                    $total++;
                    if ($p->stock < $s->min_stock) {
                        $excluded['stock']++;
                        continue;
                    }
                    if ($s->exclude_pallet && $p->parcel_or_pallet === 'pallet') {
                        $excluded['pallet']++;
                        continue;
                    }
                    if ($s->max_packages !== null && $p->packages !== null && $p->packages > $s->max_packages) {
                        $excluded['packages']++;
                        continue;
                    }
                    if ($p->b2b_price === null || $p->b2b_price <= 0) {
                        $excluded['no_price']++;
                        continue;
                    }
                    $q = $this->quoteFor($p->sku, $p->category_path, $p->b2b_price, $p->webshop_price, $s, $overrides);
                    if (($s->min_price !== null && $q['price'] < $s->min_price) || ($s->max_price !== null && $q['price'] > $s->max_price)) {
                        $excluded['price_range']++;
                        continue;
                    }
                    if ($q['profit_net'] < $s->min_profit_pln) {
                        $excluded['min_profit']++;
                        continue;
                    }
                    $items[] = [
                        'id' => $p->id, 'sku' => $p->sku, 'title' => $p->title, 'category_path' => $p->category_path,
                        'stock' => $p->stock, 'b2b_price' => $p->b2b_price, 'webshop_price' => $p->webshop_price,
                        'image' => $p->images[0] ?? null,
                    ] + $q;
                }
            });

        // Limit na kategorię: zostawiamy produkty z największym stanem.
        if ($s->max_per_category !== null && $s->max_per_category > 0) {
            usort($items, fn ($a, $b) => [$a['category_path'], $b['stock']] <=> [$b['category_path'], $a['stock']]);
            $kept = [];
            $perCat = [];
            foreach ($items as $it) {
                $c = $it['category_path'];
                $perCat[$c] = ($perCat[$c] ?? 0) + 1;
                if ($perCat[$c] > $s->max_per_category) {
                    $excluded['category_limit']++;
                    continue;
                }
                $kept[] = $it;
            }
            $items = $kept;
        }

        return ['items' => $items, 'excluded' => $excluded, 'total' => $total];
    }
}
