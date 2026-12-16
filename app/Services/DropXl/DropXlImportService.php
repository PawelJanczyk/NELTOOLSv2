<?php

namespace App\Services\DropXl;

use App\Models\DropxlImport;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Models\SyncSetting;
use App\Services\ShopifyClient;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Import produktów DropXL do Shopify. Ustawienie dropxl_settings.new_status:
 *  - active (domyślnie) — produkt od razu ACTIVE i opublikowany w tych samych kanałach sprzedaży,
 *    co produkty Songmics (lista kanałów z ustawień synchronizacji Songmics),
 *  - draft — szkic bez publikacji w żadnym kanale.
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

    public const CANCEL_KEY = 'dropxl:import_cancel';

    /** Czy nowe produkty mają być od razu aktywne i opublikowane. */
    public function publishesActive(?DropxlSetting $settings = null): bool
    {
        return (($settings ?? DropxlSetting::current())->new_status ?? 'active') !== 'draft';
    }

    /** Kanały sprzedaży: te same co dla Songmics (puste ustawienie = wszystkie kanały). */
    public function channelNames(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) (SyncSetting::current()->sales_channels ?? '')))));
    }

    /** Ustawia ACTIVE i publikuje w kanałach jak Songmics. Zwraca null albo ostrzeżenie (wyjątek = nie udało się aktywować). */
    public function activateAndPublish(string $productId): ?string
    {
        $this->shopify->setProductStatus($productId, 'ACTIVE');

        return $this->publish($productId);
    }

    /** Publikuje produkt w kanałach jak Songmics. Zwraca null albo opis problemu. */
    private function publish(string $productId): ?string
    {
        try {
            $ids = $this->shopify->resolvePublicationIds($this->channelNames());
            if ($ids === []) {
                return 'Nie znaleziono kanałów sprzedaży (sprawdź uprawnienie read_publications) — produkt aktywny, ale nieopublikowany.';
            }
            $this->shopify->publishProduct($productId, $ids);

            return null;
        } catch (Throwable $e) {
            return 'Aktywny, ale publikacja w kanałach nie powiodła się: '.mb_substr($e->getMessage(), 0, 300);
        }
    }

    public function cancel(): void
    {
        Cache::put(self::CANCEL_KEY, true, now()->addHour());
    }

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
        // Gotowe = utworzone albo trwale pominięte; produkty z błędem próbujemy ponownie.
        $done = DropxlImport::whereIn('status', ['created', 'skipped'])->pluck('sku')->flip();
        if (DropxlSetting::current()->import_mode !== 'all') {
            return $this->pickedCandidates($limit, $done);
        }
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

    /**
     * Ręcznie zaznaczone produkty: bez filtrów z „Ceny i filtry” (sam je wybrałeś) — tylko twarde wymagania
     * sprawdza validate(). Szybkie: czyta tylko zaznaczone wiersze, nie cały katalog.
     */
    private function pickedCandidates(int $limit, $done): array
    {
        $settings = DropxlSetting::current();
        $overrides = $this->pricing->categoryOverrides();
        $failed = DropxlImport::where('status', 'failed')->pluck('sku')->flip();
        $rows = DropxlProduct::query()
            ->join('dropxl_picks', 'dropxl_picks.sku', '=', 'dropxl_products.sku')
            ->select(['dropxl_products.id', 'dropxl_products.sku', 'title', 'category_path', 'stock', 'b2b_price', 'webshop_price', 'images'])
            ->orderBy('dropxl_picks.id')
            ->get()
            ->reject(fn ($p) => isset($done[$p->sku]))
            ->sortBy(fn ($p) => isset($failed[$p->sku]) ? 1 : 0) // ponowne próby na końcu
            ->take($limit);
        $out = [];
        foreach ($rows as $p) {
            $q = $p->b2b_price > 0
                ? $this->pricing->quote($p->b2b_price, $p->webshop_price, $settings, $this->pricing->markupForPath($p->category_path, $overrides))
                : ['price' => 0.0, 'profit_net' => 0.0];
            $out[] = ['id' => $p->id, 'sku' => $p->sku, 'title' => $p->title, 'category_path' => $p->category_path, 'stock' => $p->stock,
                'b2b_price' => $p->b2b_price, 'webshop_price' => $p->webshop_price, 'image' => $p->images[0] ?? null] + $q;
        }

        return $out;
    }

    /** Ile zaznaczonych produktów jeszcze czeka na import. */
    public function pickedWaiting(): int
    {
        return \App\Models\DropxlPick::query()
            ->whereNotIn('sku', DropxlImport::whereIn('status', ['created', 'skipped'])->select('sku'))
            ->count();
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

    public function markQueued(int $limit, string $kind = 'import'): void
    {
        Cache::forget(self::CANCEL_KEY);
        $this->saveStatus(['state' => 'queued', 'kind' => $kind, 'limit' => $limit, 'done' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0,
            'current' => null, 'recent' => [], 'started' => time()]);
    }

    /** Dopisuje pozycję do listy „ostatnio przetworzone” (max 15, najnowsze na górze). */
    /** @var array<int, array<string, mixed>> pełna lista do raportu */
    private array $reportItems = [];

    private function pushRecent(array &$st, string $sku, ?string $title, string $result, ?string $message = null, ?string $productId = null): void
    {
        $this->reportItems[] = ['sku' => $sku, 'title' => mb_substr((string) $title, 0, 200), 'result' => $result,
            'message' => $message ? mb_substr($message, 0, 500) : null, 'product_id' => $productId];
        array_unshift($st['recent'], ['sku' => $sku, 'title' => mb_substr((string) $title, 0, 140), 'result' => $result,
            'message' => $message ? mb_substr($message, 0, 220) : null]);
        $st['recent'] = array_slice($st['recent'], 0, 15);
    }

    /** Aktywuje i publikuje produkty utworzone wcześniej jako szkice (bez tych, które zniknęły z oferty). */
    public function activateCreated(?callable $log = null): array
    {
        if ($reason = $this->blocker()) {
            $this->saveStatus(['state' => 'failed', 'kind' => 'activate', 'error' => $reason]);
            throw new RuntimeException($reason);
        }
        $rows = DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')->whereNull('missing_since')->orderBy('id')->get();
        $this->reportItems = [];
        $st = ['state' => 'running', 'kind' => 'activate', 'limit' => $rows->count(), 'done' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0,
            'current' => null, 'recent' => [], 'started' => time()];
        $this->saveStatus($st);
        foreach ($rows as $imp) {
            if (Cache::pull(self::CANCEL_KEY)) {
                $st['state'] = 'cancelled';
                break;
            }
            $st['current'] = $imp->title;
            $this->saveStatus($st);
            $log && $log("→ {$imp->sku} {$imp->title}");
            try {
                $problem = $this->activateAndPublish($imp->shopify_product_id);
                $imp->update(['message' => $problem, 'shopify_status' => 'active']);
                $st['created']++;
                $this->pushRecent($st, $imp->sku, $imp->title, $problem ? 'warn' : 'activated', $problem, $imp->shopify_product_id);
            } catch (Throwable $e) {
                $st['failed']++;
                $this->pushRecent($st, $imp->sku, $imp->title, 'failed', $e->getMessage(), $imp->shopify_product_id);
            }
            $st['done']++;
            $this->saveStatus($st);
        }
        if ($st['state'] === 'running') {
            $st['state'] = 'completed';
        }
        $st['current'] = null;
        $st['report_id'] = $this->saveReport($st);
        $this->saveStatus($st);

        return $st;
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
        $active = $this->publishesActive($settings);
        $candidates = $this->nextCandidates($limit);
        $this->reportItems = [];
        $st = ['state' => 'running', 'kind' => 'import', 'limit' => count($candidates), 'done' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0,
            'batch' => $batch, 'current' => null, 'recent' => [], 'started' => (int) ($this->status()['started'] ?? time()), 'active' => $active];
        $this->saveStatus($st);

        foreach ($candidates as $c) {
            if (Cache::pull(self::CANCEL_KEY)) {
                $st['state'] = 'cancelled';
                break;
            }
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
                    $this->pushRecent($st, $p->sku, $p->title, 'skipped', $problem);
                } elseif ($existing = $this->shopify->findVariantBySkuOrBarcode($p->sku, $p->ean)) {
                    DropxlImport::updateOrCreate(['sku' => $p->sku], $record + [
                        'status' => 'skipped', 'shopify_product_id' => $existing['product_id'],
                        'message' => 'Już jest w sklepie: „'.mb_substr($existing['title'], 0, 120).'” ('.$existing['status'].') — nie tworzę duplikatu.',
                    ]);
                    $st['skipped']++;
                    $this->pushRecent($st, $p->sku, $p->title, 'skipped', 'Już jest w sklepie — bez duplikatu.', $existing['product_id']);
                } else {
                    $quote = $this->pricing->quote($p->b2b_price, $p->webshop_price, $settings, $this->pricing->markupForPath($p->category_path, $overrides));
                    $created = $this->shopify->createProduct($this->payload($p, $settings, $quote['price'], $active));
                    $warning = $active ? $this->publish($created['product_id']) : null;
                    DropxlImport::updateOrCreate(['sku' => $p->sku], $record + [
                        'status' => 'created', 'shopify_product_id' => $created['product_id'],
                        'shopify_variant_id' => $created['variant_id'], 'price' => $quote['price'], 'message' => $warning,
                        'last_stock' => max(0, (int) $p->stock), 'synced_at' => now(),
                        'shopify_status' => $active ? 'active' : 'draft',
                    ]);
                    $st['created']++;
                    $this->pushRecent($st, $p->sku, $p->title, $warning ? 'warn' : 'created', $warning, $created['product_id']);
                }
            } catch (Throwable $e) {
                DropxlImport::updateOrCreate(['sku' => $p->sku], $record + ['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 2000)]);
                $st['failed']++;
                $this->pushRecent($st, $p->sku, $p->title, 'failed', $e->getMessage());
            }
            // zaimportowany albo trwale pominięty → znika z „zaznaczonych do importu”
            if (DropxlImport::where('sku', $p->sku)->whereIn('status', ['created', 'skipped'])->exists()) {
                \App\Models\DropxlPick::where('sku', $p->sku)->delete();
            }
            $st['done']++;
            $this->saveStatus($st);
        }

        if ($st['state'] === 'running') {
            $st['state'] = 'completed';
        }
        $st['current'] = null;
        $st['report_id'] = $this->saveReport($st);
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
    public function payload(DropxlProduct $p, DropxlSetting $settings, float $price, ?bool $active = null): array
    {
        $body = trim((string) $p->description_html);
        if ($p->properties_html) {
            $body .= "\n<h3>Specyfikacja</h3>\n".$p->properties_html;
        }
        $body .= $this->gpsr->footerHtml($p, $settings);

        $rules = $this->rulesForPath($p->category_path);
        $collection = $this->collectionId($rules['collection']);

        $active ??= $this->publishesActive($settings);

        return [
            'title' => $p->title,
            'body_html' => $body,
            'vendor' => 'NELHOME.pl',
            'supplier' => self::SUPPLIER,
            'product_type' => $this->productType($p),
            'tags' => array_values(array_unique(array_merge([self::TAG], $rules['tags']))),
            'status' => $active ? 'ACTIVE' : 'DRAFT',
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

    private function saveReport(array $st): ?int
    {
        try {
            $summary = array_intersect_key($st, array_flip(['limit', 'done', 'created', 'skipped', 'failed', 'batch', 'active']));

            return \App\Models\DropxlReport::record($st['kind'] ?? 'import', $st['state'], $st['started'] ?? null, $summary, $this->reportItems)->id;
        } catch (Throwable) {
            return null; // raport nie może zepsuć importu
        }
    }

    private function saveStatus(array $status): void
    {
        $status['updated'] = time();
        Cache::put(self::STATUS_KEY, $status, now()->addDay());
    }
}
