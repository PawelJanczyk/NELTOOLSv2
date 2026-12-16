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
        private readonly DropXlTaxonomy $taxonomy,
    ) {
    }

    /** @var array<string, string>|null  kolekcje ręczne: tytuł (małe litery) => gid */
    private ?array $manualCollections = null;

    /** @var array<string, array{collection: ?string, tags: array<int,string>}>|null */
    private ?array $categoryRules = null;

    /**
     * Kolekcja i dodatkowe tagi dla ścieżki kategorii: najbardziej szczegółowa wybrana kategoria-przodek z ustawieniem.
     *
     * @return array{collection: ?string, tags: array<int,string>}
     */
    public function rulesForPath(string $categoryPath): array
    {
        $this->categoryRules ??= \App\Models\DropxlCategory::query()
            ->where(fn ($q) => $q->whereNotNull('collection_title')->orWhereNotNull('extra_tags'))
            ->get(['path', 'collection_title', 'extra_tags'])
            ->mapWithKeys(fn ($c) => [$c->path => [
                'collection' => $c->collection_title ? trim($c->collection_title) : null,
                'tags' => array_values(array_filter(array_map('trim', explode(',', (string) $c->extra_tags)))),
            ]])->all();

        $collection = null;
        $tags = [];
        $bestC = -1;
        $bestT = -1;
        foreach ($this->categoryRules as $path => $r) {
            if ($categoryPath !== $path && ! str_starts_with($categoryPath, $path.' > ')) {
                continue;
            }
            if ($r['collection'] && strlen($path) > $bestC) {
                $collection = $r['collection'];
                $bestC = strlen($path);
            }
            if ($r['tags'] && strlen($path) > $bestT) {
                $tags = $r['tags'];
                $bestT = strlen($path);
            }
        }

        return ['collection' => $collection, 'tags' => $tags];
    }

    /** gid kolekcji ręcznej o danym tytule — tworzona, jeśli jej nie ma. */
    private function collectionId(?string $title): ?string
    {
        if (! $title) {
            return null;
        }
        $this->manualCollections ??= $this->shopify->fetchManualCollections();
        $key = mb_strtolower($title);
        if (! isset($this->manualCollections[$key])) {
            $this->manualCollections[$key] = $this->shopify->createCollection($title);
        }

        return $this->manualCollections[$key];
    }

    /** Kategoria Shopify dla produktu: z kategorii Google podanej przez DropXL, awaryjnie wyszukiwanie po nazwie. */
    public function categoryFor(DropxlProduct $p): ?string
    {
        $id = $this->taxonomy->shopifyCategoryFor($p->google_category_id);
        if ($id !== null) {
            return $id;
        }
        $segments = explode(' > ', $p->category_path);
        try {
            return $this->shopify->suggestTaxonomyCategory((string) end($segments));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Uzupełnia już utworzone szkice o kategorię, wagę, typ i kolekcję (np. po zmianie zasad).
     *
     * @return array{updated: int, failed: int, missing: int}
     */
    public function repairCreated(?callable $log = null): array
    {
        if ($reason = $this->blocker()) {
            throw new RuntimeException($reason);
        }
        $out = ['updated' => 0, 'failed' => 0, 'missing' => 0];
        foreach (DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')->get() as $imp) {
            $p = DropxlProduct::where('sku', $imp->sku)->first();
            if ($p === null) {
                $out['missing']++;
                continue;
            }
            try {
                $rules = $this->rulesForPath($p->category_path);
                $collection = $this->collectionId($rules['collection']);
                $this->shopify->updateProductDetails($imp->shopify_product_id, $this->categoryFor($p),
                    $this->productType($p), $collection ? [$collection] : []);
                if ($rules['tags']) {
                    $this->shopify->addProductTags($imp->shopify_product_id, $rules['tags']);
                }
                if ($p->weight > 0 && $imp->shopify_variant_id) {
                    $this->shopify->updateVariantWeight($imp->shopify_product_id, $imp->shopify_variant_id, (float) $p->weight);
                }
                $imp->update(['message' => 'Uzupełniono kategorię, wagę i kolekcję '.now()->format('d.m H:i').'.']);
                $out['updated']++;
                $log && $log("✓ {$imp->sku}");
            } catch (Throwable $e) {
                $imp->update(['message' => 'Uzupełnianie nieudane: '.mb_substr($e->getMessage(), 0, 1500)]);
                $out['failed']++;
            }
        }

        return $out;
    }

    /** Typ produktu: najbardziej szczegółowa kategoria DropXL (po polsku). */
    public function productType(DropxlProduct $p): ?string
    {
        $segments = explode(' > ', $p->category_path);

        return end($segments) ?: null;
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
        $onlyPicked = DropxlSetting::current()->import_mode !== 'all';
        $picked = $onlyPicked ? \App\Models\DropxlPick::pluck('sku')->flip() : null;
        $byCategory = [];
        foreach ($this->pricing->candidates()['items'] as $it) {
            if (isset($done[$it['sku']]) || ($picked !== null && ! isset($picked[$it['sku']]))) {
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

            $record = ['ean' => $p->ean, 'title' => mb_substr($p->title, 0, 500), 'b2b_price' => $p->b2b_price, 'batch' => $batch,
                'category_path' => mb_substr($p->category_path, 0, 500)];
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
                        'last_stock' => max(0, (int) $p->stock), 'synced_at' => now(),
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

        $rules = $this->rulesForPath($p->category_path);
        $collection = $this->collectionId($rules['collection']);

        // Celowo NIE wywołujemy publishProduct — produkt nie trafia do żadnego kanału sprzedaży.
        return [
            'title' => $p->title,
            'body_html' => $body,
            'vendor' => 'NELHOME.pl',
            'supplier' => self::SUPPLIER,
            'product_type' => $this->productType($p),
            'tags' => array_values(array_unique(array_merge([self::TAG], $rules['tags']))),
            'status' => 'DRAFT',          // szkic: niewidoczny w sklepie i w Google
            'sku' => $p->sku,
            'barcode' => $p->ean,
            'price' => $price,
            'compare_at_price' => null,
            'inventory' => max(0, (int) $p->stock),
            'images' => $p->images ?? [],
            'category_id' => $this->categoryFor($p),
            'weight_kg' => $p->weight > 0 ? (float) $p->weight : null,
            'collection_ids' => $collection ? [$collection] : [],
        ];
    }

    private function saveStatus(array $status): void
    {
        $status['updated'] = time();
        Cache::put(self::STATUS_KEY, $status, now()->addDay());
    }
}
