<?php

namespace App\Services\DropXl;

use App\Models\DropxlImport;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\ShopifyClient;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Import produktów DropXL do Shopify — ZAWSZE jako szkic (DRAFT) i BEZ publikacji w żadnym kanale
 * (sklep internetowy, Google & YouTube, Facebook…). Nic nie trafia do Google Merchant, dopóki
 * produkt nie zostanie ręcznie aktywowany i opublikowany w kanale Google.
 *
 * Zabezpieczenia:
 *  - pomijamy produkty, które już są w sklepie (to samo SKU albo EAN) — żadnych duplikatów,
 *  - tylko produkty po filtrach z zakładki „Ceny i filtry” (stan, paleta, zarobek…),
 *  - tylko ze zdjęciem i z EAN (Google wymaga poprawnego GTIN),
 *  - nazwa hurtowni nie może pojawić się w tytule ani opisie (kontrola przed wysłaniem),
 *  - marka (vendor) = NELHOME.pl, ukryte oznaczenie dostawcy nelhome.supplier = dropxl.
 */
class DropXlImportService
{
    public const STATUS_KEY = 'dropxl:import_status';

    public const SUPPLIER = 'dropxl';

    public const TAG = 'nel-import-test';

    public function __construct(
        private readonly ShopifyClient $shopify,
        private readonly DropXlPricing $pricing,
        private readonly DropXlBrandScrubber $scrubber,
        private readonly DropXlGpsr $gpsr,
    ) {
    }

    /** Czy można wysyłać do Shopify (konfiguracja + włączone zapisy). Zwraca powód blokady albo null. */
    public function blocker(): ?string
    {
        if (! $this->shopify->isConfigured()) {
            return 'Brak połączenia z Shopify (token / domena w ustawieniach).';
        }
        if (! $this->shopify->writesEnabled()) {
            return 'Zapisy do Shopify są wyłączone (SHOPIFY_ENABLE_WRITES=false).';
        }
        if (! config('neltools.shopify.location_id')) {
            return 'Brak SHOPIFY_LOCATION_ID — nie wiadomo, w której lokalizacji ustawić stan.';
        }

        return null;
    }

    /**
     * Kolejne produkty do importu: po filtrach cenowych, jeszcze nie importowane,
     * rozłożone po kategoriach (po kolei z każdej wybranej kategorii).
     *
     * @return array<int, array<string, mixed>>
     */
    public function nextCandidates(int $limit): array
    {
        $done = DropxlImport::pluck('sku')->flip();
        $byCategory = [];
        foreach ($this->pricing->candidates()['items'] as $it) {
            if (isset($done[$it['sku']])) {
                continue;
            }
            $byCategory[$it['category_path']][] = $it;
        }
        foreach ($byCategory as &$list) {
            usort($list, fn ($a, $b) => $b['stock'] <=> $a['stock']);
        }
        unset($list);

        $out = [];
        while (count($out) < $limit && $byCategory !== []) {
            foreach (array_keys($byCategory) as $cat) {
                $out[] = array_shift($byCategory[$cat]);
                if ($byCategory[$cat] === []) {
                    unset($byCategory[$cat]);
                }
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    public function status(): array
    {
        return Cache::get(self::STATUS_KEY, ['state' => 'idle']);
    }

    public function isRunning(): bool
    {
        $s = $this->status();

        return in_array($s['state'] ?? null, ['queued', 'running'], true)
            && (time() - ($s['updated'] ?? 0)) < 600;
    }

    public function markQueued(int $limit): void
    {
        $this->saveStatus(['state' => 'queued', 'limit' => $limit, 'done' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'current' => null]);
    }

    /** Importuje do $limit produktów. Wywoływane z konsoli (dropxl:import) albo z panelu. */
    public function importBatch(int $limit = 10, ?callable $log = null): array
    {
        if ($reason = $this->blocker()) {
            $this->saveStatus(['state' => 'failed', 'error' => $reason]);
            throw new RuntimeException($reason);
        }

        $settings = DropxlSetting::current();
        $overrides = $this->pricing->categoryOverrides();
        $batch = (int) DropxlImport::max('batch') + 1;
        $candidates = $this->nextCandidates($limit);
        $st = ['state' => 'running', 'limit' => count($candidates), 'done' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'batch' => $batch, 'current' => null];
        $this->saveStatus($st);

        foreach ($candidates as $c) {
            $p = DropxlProduct::where('sku', $c['sku'])->first();
            if ($p === null) {
                continue;
            }
            $st['current'] = $p->title;
            $this->saveStatus($st);
            $log && $log("→ {$p->sku} {$p->title}");

            $record = ['ean' => $p->ean, 'title' => mb_substr($p->title, 0, 500), 'b2b_price' => $p->b2b_price, 'batch' => $batch];
            try {
                $problem = $this->validate($p);
                if ($problem !== null) {
                    DropxlImport::updateOrCreate(['sku' => $p->sku], $record + ['status' => 'skipped', 'message' => $problem]);
                    $st['skipped']++;
                } elseif ($existing = $this->shopify->findVariantBySkuOrBarcode($p->sku, $p->ean)) {
                    DropxlImport::updateOrCreate(['sku' => $p->sku], $record + [
                        'status' => 'skipped', 'shopify_product_id' => $existing['product_id'],
                        'message' => 'Już jest w sklepie: „'.mb_substr($existing['title'], 0, 120).'” ('.$existing['status'].') — nie tworzę duplikatu.',
                    ]);
                    $st['skipped']++;
                } else {
                    $quote = $this->pricing->quote($p->b2b_price, $p->webshop_price, $settings, $this->pricing->markupForPath($p->category_path, $overrides));
                    $created = $this->shopify->createProduct($this->payload($p, $settings, $quote['price']));
                    DropxlImport::updateOrCreate(['sku' => $p->sku], $record + [
                        'status' => 'created', 'shopify_product_id' => $created['product_id'],
                        'shopify_variant_id' => $created['variant_id'], 'price' => $quote['price'], 'message' => null,
                    ]);
                    $st['created']++;
                }
            } catch (Throwable $e) {
                DropxlImport::updateOrCreate(['sku' => $p->sku], $record + ['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 2000)]);
                $st['failed']++;
            }
            $st['done']++;
            $this->saveStatus($st);
        }

        $st['state'] = 'completed';
        $st['current'] = null;
        $this->saveStatus($st);

        return $st;
    }

    /** Powód, dla którego produktu NIE wysyłamy (null = OK). */
    public function validate(DropxlProduct $p): ?string
    {
        if (! $p->ean || ! preg_match('/^\d{8,14}$/', $p->ean)) {
            return 'Brak poprawnego kodu EAN (Google Merchant go wymaga).';
        }
        if (empty($p->images)) {
            return 'Brak zdjęć.';
        }
        foreach ([$p->title, $p->description_html, $p->properties_html] as $text) {
            if ($this->scrubber->containsBrand($text)) {
                return 'Tytuł lub opis nadal zawiera nazwę hurtowni — pominięto dla bezpieczeństwa.';
            }
        }
        if ($p->b2b_price === null || $p->b2b_price <= 0) {
            return 'Brak ceny zakupu.';
        }

        return null;
    }

    /** Dane produktu do Shopify. */
    public function payload(DropxlProduct $p, DropxlSetting $settings, float $price): array
    {
        $body = trim((string) $p->description_html);
        if ($p->properties_html) {
            $body .= "\n<h3>Specyfikacja</h3>\n".$p->properties_html;
        }
        $body .= $this->gpsr->footerHtml($p, $settings);

        $segments = explode(' > ', $p->category_path);
        $productType = end($segments) ?: null;

        $categoryId = null;
        try {
            $categoryId = $productType ? $this->shopify->suggestTaxonomyCategory($productType) : null;
        } catch (Throwable) {
            $categoryId = null;
        }

        // Celowo NIE wywołujemy publishProduct — produkt nie trafia do żadnego kanału sprzedaży.
        return [
            'title' => $p->title,
            'body_html' => $body,
            'vendor' => 'NELHOME.pl',
            'supplier' => self::SUPPLIER,
            'product_type' => $productType,
            'tags' => [self::TAG],
            'status' => 'DRAFT',          // szkic: niewidoczny w sklepie i w Google
            'sku' => $p->sku,
            'barcode' => $p->ean,
            'price' => $price,
            'compare_at_price' => null,
            'inventory' => max(0, (int) $p->stock),
            'images' => $p->images ?? [],
            'category_id' => $categoryId,
        ];
    }

    private function saveStatus(array $status): void
    {
        $status['updated'] = time();
        Cache::put(self::STATUS_KEY, $status, now()->addDay());
    }
}
