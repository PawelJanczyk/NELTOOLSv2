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
        return $this->quoteWith($b2bNet, $webshopPrice, $this->config($s), $categoryMarkup);
    }

    /** Ustawienia cen jako zwykła tablica — odczyt pól modelu jest wolny, a candidates() liczy dziesiątki tysięcy cen. */
    private function config(DropxlSetting $s): array
    {
        return [
            'vat' => 1 + $s->vat_percent / 100,
            'mode' => $s->price_mode,
            'correction' => (float) $s->webshop_correction_percent,
            'markup' => (float) $s->markup_percent,
            'rounding' => $s->rounding_mode,
        ];
    }

    private function quoteWith(float $b2bNet, ?float $webshopPrice, array $c, ?float $categoryMarkup): array
    {
        $vat = $c['vat'];
        $costGross = $b2bNet * $vat;
        $markup = null;

        if ($c['mode'] === 'vs_webshop' && $webshopPrice !== null && $webshopPrice > 0) {
            $raw = $webshopPrice * (1 + $c['correction'] / 100);
        } else {
            $markup = $categoryMarkup ?? $c['markup'];
            $raw = $costGross * (1 + $markup / 100);
        }

        $price = $this->calculator->applyRounding(max(0.0, $raw), $c['rounding']);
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

        // Szybko: bez modeli Eloquent i bez tytułów/zdjęć (te dociąga withDetails() tylko dla wyświetlanych wierszy).
        // Narzut kategorii liczony raz na ścieżkę, nie dla każdego produktu.
        $markupByPath = [];
        $rules = $this->productRules();
        $cfg = $this->config($s);
        $minStock = (int) $s->min_stock;
        $excludePallet = (bool) $s->exclude_pallet;
        $maxPackages = $s->max_packages;
        $minPrice = $s->min_price;
        $maxPrice = $s->max_price;
        $minProfit = $s->min_profit_pln;
        DropxlProduct::query()->toBase()
            ->select(['id', 'sku', 'category_path', 'stock', 'b2b_price', 'webshop_price', 'parcel_or_pallet', 'packages'])
            ->chunkById(5000, function ($chunk) use (&$items, &$excluded, &$total, &$markupByPath, $rules, $s, $cfg, $overrides, $minStock, $excludePallet, $maxPackages, $minPrice, $maxPrice, $minProfit): void {
                foreach ($chunk as $p) {
                    $total++;
                    $stock = (int) $p->stock;
                    if ($stock < $minStock) {
                        $excluded['stock']++;
                        continue;
                    }
                    if ($excludePallet && $p->parcel_or_pallet === 'pallet') {
                        $excluded['pallet']++;
                        continue;
                    }
                    if ($maxPackages !== null && $p->packages !== null && (int) $p->packages > $maxPackages) {
                        $excluded['packages']++;
                        continue;
                    }
                    $b2b = $p->b2b_price === null ? null : (float) $p->b2b_price;
                    if ($b2b === null || $b2b <= 0) {
                        $excluded['no_price']++;
                        continue;
                    }
                    $webshop = $p->webshop_price === null ? null : (float) $p->webshop_price;
                    $sku = (string) $p->sku;
                    $path = (string) $p->category_path;
                    if (isset($rules[$sku])) {
                        $q = $this->quoteFor($sku, $path, $b2b, $webshop, $s, $overrides);
                    } else {
                        if (! array_key_exists($path, $markupByPath)) {
                            $markupByPath[$path] = $this->markupForPath($path, $overrides);
                        }
                        $q = $this->quoteWith($b2b, $webshop, $cfg, $markupByPath[$path]) + ['rule' => null];
                    }
                    if (($minPrice !== null && $q['price'] < $minPrice) || ($maxPrice !== null && $q['price'] > $maxPrice)) {
                        $excluded['price_range']++;
                        continue;
                    }
                    if ($q['profit_net'] < $minProfit) {
                        $excluded['min_profit']++;
                        continue;
                    }
                    $items[] = [
                        'id' => (int) $p->id, 'sku' => $sku, 'category_path' => $path,
                        'stock' => $stock, 'b2b_price' => $b2b, 'webshop_price' => $webshop,
                    ] + $q;
                }
            }, 'id');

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

    /**
     * Dociąga tytuł i pierwsze zdjęcie dla podanych pozycji (np. jednej strony tabeli).
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function withDetails(array $items): array
    {
        $ids = array_column($items, 'id');
        $rows = $ids === [] ? collect() : DropxlProduct::query()->toBase()->whereIn('id', $ids)->get(['id', 'title', 'images'])->keyBy('id');
        foreach ($items as &$it) {
            $r = $rows[$it['id']] ?? null;
            $images = $r ? json_decode((string) $r->images, true) : null;
            $it['title'] = $r->title ?? ($it['title'] ?? '');
            $it['image'] = is_array($images) ? ($images[0] ?? null) : null;
        }
        unset($it);

        return $items;
    }
}
