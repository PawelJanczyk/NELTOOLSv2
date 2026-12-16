<?php

namespace App\Services;

use App\Models\MissingProduct;
use App\Models\SyncProduct;
use App\Models\SyncRun;
use App\Models\SyncSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Orkiestracja pełnego procesu synchronizacji:
 *
 *   CSV (URL/upload) → parser → pobranie wariantów Shopify → matcher
 *   → wyliczenie cen → zapis raportu (sync_run + sync_products)
 *   → wykonanie akcji (tylko gdy SHOPIFY_ENABLE_WRITES=true)
 *
 * Ta sama logika dla automatu i ręcznego importu.
 */
class SongmicsSyncService
{
    /** Tag oznaczający produkt w promocji. */
    public const PROMO_TAG = 'promocja';

    public const PROMO_TAG_LC = 'promocja';

    /** Ukryte oznaczenie dostawcy dla produktów z pliku Songmics (metapole nelhome.supplier). */
    public const SUPPLIER = 'songmics';

    /** @var array<string, array<string, string>> EAN => [product_id => status] — do wykrywania duplikatów przy aktywacji */
    private array $barcodeIndex = [];

    /** @var array<string, true> EAN-y aktywowane w bieżącym przebiegu */
    private array $activatedBarcodes = [];

    /** @var array<string, true> produkty aktywowane w bieżącym przebiegu */
    private array $activatedProducts = [];

    public function __construct(
        private readonly SongmicsCsvParser $parser,
        private readonly PriceCalculator $calculator,
        private readonly ShopifyClient $shopify,
        private readonly ProductMatcher $matcher,
        private readonly ProductContentBuilder $contentBuilder,
        private readonly AiContentService $ai,
    ) {
    }

    /** Pobiera CSV z URL do pliku tymczasowego i uruchamia synchronizację. */
    public function syncFromUrl(?string $url = null, ?callable $log = null): SyncRun
    {
        $settings = SyncSetting::current();
        $url = $url ?: ($settings->csv_url ?: config('neltools.songmics.default_csv_url'));

        $log && $log("Pobieranie CSV: {$url}");
        $path = $this->downloadCsv($url);

        try {
            return $this->sync($path, 'url', $url, $log);
        } finally {
            @unlink($path);
        }
    }

    /** Uruchamia synchronizację z lokalnego pliku (ręczny upload). */
    public function syncFromFile(string $path, string $originalName, ?callable $log = null): SyncRun
    {
        return $this->sync($path, 'upload', $originalName, $log);
    }

    /** Test pobrania pliku bez uruchamiania synchronizacji. */
    public function testDownload(?string $url = null): array
    {
        $settings = SyncSetting::current();
        $url = $url ?: ($settings->csv_url ?: config('neltools.songmics.default_csv_url'));

        $path = $this->downloadCsv($url);
        try {
            $result = $this->parser->parseFile($path);

            return [
                'ok' => true,
                'url' => $url,
                'size_bytes' => filesize($path),
                'products' => count($result['products']),
                'warnings' => count($result['warnings']),
            ];
        } finally {
            @unlink($path);
        }
    }

    private function sync(string $csvPath, string $sourceType, string $sourceReference, ?callable $log = null): SyncRun
    {
        $settings = SyncSetting::current();
        $dryRun = ! $this->shopify->writesEnabled();

        $run = SyncRun::create([
            'source_type' => $sourceType,
            'source_reference' => $sourceReference,
            'status' => 'running',
            'dry_run' => $dryRun,
            'started_at' => now(),
            'settings_snapshot' => $settings->only([
                'supplier_discount_percent', 'margin_percent', 'rounding_mode',
                'update_stock_existing', 'price_mode_existing', 'add_new_products',
                'new_product_status', 'set_stock_zero_for_missing',
            ]),
        ]);

        try {
            // 1. Parsowanie CSV
            $log && $log('Parsowanie CSV…');
            $parsed = $this->parser->parseFile($csvPath);
            $csvProducts = $parsed['products'];
            $run->update(['csv_total' => count($csvProducts)]);
            $log && $log('Produktów w CSV: '.count($csvProducts).', ostrzeżeń: '.count($parsed['warnings']));

            // 2. Pobranie wariantów z Shopify
            $log && $log('Pobieranie produktów z Shopify…');
            $variants = $this->shopify->fetchAllVariants(function (int $page, int $total) use ($log): void {
                $log && $log("  strona {$page}, wariantów łącznie: {$total}");
            });
            $log && $log('Wariantów w Shopify: '.count($variants));
            $this->buildActivationIndex($variants);

            // 3. Porównanie (z pominięciem obcych dostawców, np. vidaXL)
            $log && $log('Porównywanie…');
            $excludedVendors = $settings->excludedVendorsNormalized();
            $matchResult = $this->matcher->match($csvProducts, $variants, $excludedVendors, self::SUPPLIER);
            if (($matchResult['excluded_count'] ?? 0) > 0) {
                $log && $log('Pominięto wariantów obcych dostawców ('.implode(', ', $excludedVendors).'): '.$matchResult['excluded_count']);
            }
            if (($matchResult['skipped_other_supplier'] ?? 0) > 0) {
                $log && $log('Brak w pliku, ale bez oznaczenia Songmics (nie ruszamy): '.$matchResult['skipped_other_supplier']);
            }

            // 4. Wyliczenie cen + zapis raportu + wyznaczenie akcji
            $log && $log('Wyliczanie cen i budowanie raportu…');
            $counters = ['stock_updated' => 0, 'price_changed' => 0, 'created' => 0, 'set_stock_zero' => 0, 'errors' => 0, 'create_limit_reached' => 0, 'ai_input' => 0, 'ai_output' => 0, 'ai_errors' => 0];

            foreach ($matchResult['matched'] as $item) {
                $this->processMatchedProduct($run, $settings, $item, $dryRun, $counters);
            }
            if (($counters['create_limit_reached'] ?? 0) > 0) {
                $log && $log('Limit tworzenia produktów na przebieg osiągnięty ('.$settings->max_new_products_per_run.') — pozostałe oznaczone jako oczekujące.');
            }

            // 5. Produkty zniknięte z CSV
            foreach ($matchResult['missing_from_csv'] as $variant) {
                $this->processMissingProduct($run, $settings, $variant, $dryRun, $counters);
            }

            $run->update([
                'count_stock_updated' => $counters['stock_updated'],
                'count_price_changed' => $counters['price_changed'],
                'count_created' => $counters['created'],
                'count_set_stock_zero' => $counters['set_stock_zero'],
                'ai_input_tokens' => $counters['ai_input'] ?? 0,
                'ai_output_tokens' => $counters['ai_output'] ?? 0,
                'ai_cost_pln' => $this->ai->costFromUsagePln($counters['ai_input'] ?? 0, $counters['ai_output'] ?? 0),
                'status' => 'completed',
                'finished_at' => now(),
            ]);
            $run->refreshCounters();

            if (($counters['ai_input'] ?? 0) > 0) {
                $cost = $this->ai->costFromUsagePln($counters['ai_input'], $counters['ai_output']);
                $log && $log('AI: '.$counters['ai_input'].' + '.$counters['ai_output'].' tokenów, koszt ~'.number_format($cost, 2).' zł'
                    .(($counters['ai_errors'] ?? 0) > 0 ? ' (błędy AI: '.$counters['ai_errors'].')' : ''));
            }

            if (($counters['supplier_marked'] ?? 0) > 0) {
                $log && $log(($dryRun ? 'Do oznaczenia' : 'Oznaczono').' jako Songmics (ukryte pole dostawcy): '.$counters['supplier_marked']
                    .(($counters['supplier_mark_errors'] ?? 0) > 0 ? ' (błędy: '.$counters['supplier_mark_errors'].')' : ''));
            }

            if (($counters['activated'] ?? 0) > 0 || ($counters['activate_skipped'] ?? 0) > 0) {
                $log && $log(($dryRun ? 'Do włączenia' : 'Włączono do sprzedaży').' szkiców z towarem: '.($counters['activated'] ?? 0)
                    .(($counters['activate_skipped'] ?? 0) > 0 ? ', pominięto (duplikat EAN / brak zdjęć): '.$counters['activate_skipped'] : ''));
            }

            $log && $log($dryRun
                ? 'DRY-RUN zakończony — żadne zmiany NIE zostały wysłane do Shopify.'
                : 'Synchronizacja zakończona.');

            return $run->refresh();
        } catch (Throwable $e) {
            $run->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'finished_at' => now(),
            ]);
            throw $e;
        }
    }

    private function processMatchedProduct(SyncRun $run, SyncSetting $settings, array $item, bool $dryRun, array &$counters): void
    {
        $variant = $item['shopify_variant'] ?? null;
        $price = $item['price'] ?? null;

        $purchase = $price !== null ? $this->calculator->purchasePrice($price, $settings->supplier_discount_percent) : null;
        $shopPrice = $price !== null ? $this->calculator->shopPrice(
            $price,
            $settings->supplier_discount_percent,
            $settings->margin_percent,
            $settings->rounding_mode,
        ) : null;

        $status = $item['comparison_status'];
        $action = 'none';
        $error = null;
        $executed = false;
        $stockAfter = null;
        $priceAfter = null;
        $activation = null;

        // Wyznaczenie akcji
        if ($status === 'existing') {
            $this->ensureSupplierMark($variant, $dryRun, $counters);
            $stockDiffers = $variant['inventory_quantity'] !== $item['stock'];
            $priceDiffers = $shopPrice !== null && $variant['price'] !== null
                && abs($variant['price'] - $shopPrice) >= 0.01;

            if ($settings->update_stock_existing && $stockDiffers) {
                $action = 'update_stock';
            }

            // Szkic, który znów ma towar → wraca do sprzedaży (patrz activationDecision).
            $activation = $this->activationDecision($settings, $variant, $item);

            // NOWA LOGIKA CEN (ochrona marży):
            // - każda zmiana ceny wchodzi AUTOMATYCZNIE (rosnąca chroni przed sprzedażą pod kosztem),
            // - spadek > PROMO_THRESHOLD → promocja: compare_at = stara cena (przekreślona) + tag,
            // - wzrost przy aktywnej promocji → zdejmij promocję (wyczyść compare_at, usuń tag),
            // - zmiana > REPORT_THRESHOLD (góra/dół) → tylko raport, bez blokady.
            if ($settings->price_mode_existing === 'update' && $priceDiffers && $variant['price'] > 0) {
                $oldShopPrice = (float) $variant['price'];
                $currentCompareAt = $variant['compare_at_price'] ?? null;
                $tags = array_map('mb_strtolower', $variant['tags'] ?? []);
                $isOnPromo = $currentCompareAt !== null && $currentCompareAt > 0
                    && in_array(self::PROMO_TAG_LC, $tags, true);

                // Baza odniesienia: przy aktywnej promocji porównujemy z compare_at (ceną sprzed promocji),
                // nie z bieżącą (promocyjną) — inaczej każdy wzrost natychmiast zdejmowałby promocję.
                $referencePrice = $isOnPromo ? (float) $currentCompareAt : $oldShopPrice;
                $changePct = ($shopPrice - $referencePrice) / $referencePrice * 100;
                $priceChangePercent = abs($changePct);

                $promoThreshold = (float) ($settings->promo_drop_threshold ?? 20);
                $reportThreshold = (float) ($settings->price_report_threshold ?? 25);

                // Domyślnie: zwykła aktualizacja ceny (bez ruszania compare_at).
                $promoAction = 'none'; // none | set_promo | clear_promo
                $compareAtToSet = null;

                if ($changePct < 0 && $priceChangePercent > $promoThreshold) {
                    // Spadek > próg → włącz/utrzymaj promocję.
                    // Wariant A: compare_at trzyma pierwotną cenę sprzed promocji.
                    $compareAtToSet = $isOnPromo ? (float) $currentCompareAt : $oldShopPrice;
                    $promoAction = 'set_promo';
                } elseif ($changePct > 0 && $isOnPromo) {
                    // Wzrost przy aktywnej promocji → zdejmij promocję.
                    $promoAction = 'clear_promo';
                } elseif ($isOnPromo && $changePct < 0 && $priceChangePercent <= $promoThreshold) {
                    // Nadal spadek, ale już nie tak głęboki — utrzymujemy promocję z oryginalnym compare_at.
                    $compareAtToSet = (float) $currentCompareAt;
                    $promoAction = 'set_promo';
                }

                $item['_promo_action'] = $promoAction;
                $item['_compare_at'] = $compareAtToSet;
                $item['_change_pct'] = round($changePct, 2);

                $action = $action === 'update_stock' ? 'update_stock_and_price' : 'update_price';

                // Raport dużych zmian (>25%) — informacyjnie, bez blokady.
                if ($priceChangePercent > $reportThreshold && ! $dryRun) {
                    \App\Models\PriceApproval::updateOrCreate(
                        ['sku' => $item['sku'], 'status' => 'reported'],
                        [
                            'shopify_product_id' => $variant['product_id'],
                            'shopify_variant_id' => $variant['variant_id'],
                            'title' => $item['title'] ?? $variant['product_title'] ?? null,
                            'old_price' => $oldShopPrice,
                            'new_price' => $shopPrice,
                            'change_percent' => round($changePct, 2),
                        ],
                    );
                    $counters['price_reported'] = ($counters['price_reported'] ?? 0) + 1;
                }
            }
            if ($priceDiffers) {
                $counters['price_changed']++; // raportujemy różnicę ceny zawsze
            }
        } elseif ($status === 'new' || $status === 'no_stock') {
            if ($settings->add_new_products) {
                $limit = (int) $settings->max_new_products_per_run;
                if ($limit > 0 && $counters['created'] >= $limit) {
                    // Osiągnięto limit tworzenia na ten przebieg — oznacz jako oczekujący.
                    $action = 'create_pending';
                    $counters['create_limit_reached']++;
                } else {
                    $content = $this->contentBuilder->build($item, $settings);
                    $action = strtolower($content['status']) === 'active' ? 'create_active' : 'create_draft';
                }
            }
        } elseif ($status === 'possible_match') {
            $action = 'needs_decision';
        }

        // Wykonanie (tylko realny tryb)
        if (! $dryRun) {
            try {
                if (in_array($action, ['update_stock', 'update_stock_and_price', 'update_stock_price_pending'], true) && $variant['inventory_item_id']) {
                    // changeFromQuantity=null → opt-out (nadpisujemy stanem z pliku niezależnie od bieżącego)
                    $this->shopify->setInventoryQuantity($variant['inventory_item_id'], $item['stock'], null);
                    $stockAfter = $item['stock'];
                    $counters['stock_updated']++;
                    $executed = true;
                }
                if (in_array($action, ['update_price', 'update_stock_and_price'], true)) {
                    $promoAction = $item['_promo_action'] ?? 'none';
                    $compareAt = $item['_compare_at'] ?? null;

                    if ($promoAction === 'set_promo') {
                        // cena + compare_at (przekreślona stara cena)
                        $this->shopify->updateVariantPrice($variant['product_id'], $variant['variant_id'], $shopPrice, $compareAt, true);
                        $this->shopify->addProductTags($variant['product_id'], [self::PROMO_TAG]);
                        $counters['promo_set'] = ($counters['promo_set'] ?? 0) + 1;
                    } elseif ($promoAction === 'clear_promo') {
                        // wyczyść przekreślenie + usuń tag
                        $this->shopify->updateVariantPrice($variant['product_id'], $variant['variant_id'], $shopPrice, null, true);
                        $this->shopify->removeProductTags($variant['product_id'], [self::PROMO_TAG]);
                        $counters['promo_cleared'] = ($counters['promo_cleared'] ?? 0) + 1;
                    } else {
                        // zwykła zmiana ceny, nie dotykamy compare_at
                        $this->shopify->updateVariantPrice($variant['product_id'], $variant['variant_id'], $shopPrice);
                    }
                    $priceAfter = $shopPrice;
                    $executed = true;
                }
                if ($activation === 'activate') {
                    // Najpierw stan i cena (wyżej), dopiero potem włączenie — żeby nie pokazać starego stanu.
                    $this->activateProduct($settings, $variant['product_id']);
                    $executed = true;
                }
                if (in_array($action, ['create_draft', 'create_active'], true)) {
                    $created = $this->createSingleProduct($item, $settings, $shopPrice, $counters);
                    $item['shopify_variant'] = [
                        'product_id' => $created['product_id'],
                        'variant_id' => $created['variant_id'],
                    ];
                    $variant = $item['shopify_variant'];
                    $counters['created']++;
                    $executed = true;
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
                $counters['errors']++;
            }
        } else {
            // dry-run: pokazujemy w raporcie co BY się stało
            if (in_array($action, ['update_stock', 'update_stock_and_price'], true)) {
                $stockAfter = $item['stock'];
                $counters['stock_updated']++;
            }
            if (in_array($action, ['update_price', 'update_stock_and_price'], true)) {
                $priceAfter = $shopPrice;
            }
            if (in_array($action, ['create_draft', 'create_active'], true)) {
                $counters['created']++;
            }
        }
        if ($activation !== null) {
            if ($activation === 'activate') {
                $counters['activated'] = ($counters['activated'] ?? 0) + 1;
            } else {
                $counters['activate_skipped'] = ($counters['activate_skipped'] ?? 0) + 1;
            }
            $action = $action === 'none' ? $activation : $action.'+'.$activation;
        }

        SyncProduct::create([
            'sync_run_id' => $run->id,
            'sku' => $item['sku'],
            'origin_sku' => $item['origin_sku'] ?? null,
            'ean' => $item['ean'] ?? null,
            'brand' => $item['brand'] ?? null,
            'category' => $item['category'] ?? null,
            'title' => $item['title'] ?? null,
            'csv_price' => $price,
            'purchase_price' => $purchase,
            'shop_price' => $shopPrice,
            'csv_stock' => $item['stock'] ?? null,
            'shopify_stock_before' => $variant['inventory_quantity'] ?? null,
            'shopify_stock_after' => $stockAfter,
            'shopify_price_before' => $variant['price'] ?? null,
            'shopify_price_after' => $priceAfter,
            'comparison_status' => $status,
            'match_method' => $item['match_method'],
            'shopify_product_id' => $variant['product_id'] ?? null,
            'shopify_variant_id' => $variant['variant_id'] ?? null,
            'shopify_inventory_item_id' => $variant['inventory_item_id'] ?? null,
            'action' => $action,
            'executed' => $executed,
            'error_message' => $error,
            'image_urls' => $item['images'] ?? [],
        ]);
    }

    /**
     * Jeśli włączone AI — generuje tytuł/opis dla produktu i zlicza tokeny.
     * Błąd AI nie przerywa tworzenia produktu (fallback na treści bez AI).
     *
     * @return array<string, mixed>|null
     */
    private function maybeGenerateAi(array $item, SyncSetting $settings, array &$counters): ?array
    {
        $wantTitle = (bool) $settings->ai_titles_enabled;
        $wantDesc = (bool) $settings->ai_descriptions_enabled;

        if (! $wantTitle && ! $wantDesc) {
            return null;
        }
        if (! $this->ai->isConfigured()) {
            return null;
        }

        try {
            $result = $this->ai->generate($item, ['title' => $wantTitle, 'description' => $wantDesc]);

            $counters['ai_input'] = ($counters['ai_input'] ?? 0) + ($result['usage']['input'] ?? 0);
            $counters['ai_output'] = ($counters['ai_output'] ?? 0) + ($result['usage']['output'] ?? 0);

            $content = [];
            if ($wantTitle && $result['title']) {
                $content['title'] = $result['title'];
            }
            if ($wantDesc && $result['description_html']) {
                $content['description'] = $result['description_html'];
                $content['meta_title'] = $result['meta_title'] ?? null;
                $content['meta_description'] = $result['meta_description'] ?? null;
            }
            $content['taxonomy_query'] = $result['taxonomy_query'] ?? null;

            return $content === [] ? null : $content;
        } catch (Throwable $e) {
            // AI zawiodło — logujemy, ale produkt i tak powstaje z treści bez AI
            $counters['ai_errors'] = ($counters['ai_errors'] ?? 0) + 1;

            return null;
        }
    }

    /**
     * Tworzy pojedynczy produkt w Shopify (AI + kolekcje + taksonomia + SEO).
     * Wspólne dla synchronizacji i masowego importu.
     *
     * @param array<string, mixed> $item  produkt z parsera
     * @param array<string, mixed> $counters  licznik (przez referencję)
     * @return array{product_id: string, variant_id: string, handle: string, status: string}
     */
    public function createSingleProduct(array $item, SyncSetting $settings, ?float $shopPrice, array &$counters): array
    {
        $aiContent = $this->maybeGenerateAi($item, $settings, $counters);
        $content = $this->contentBuilder->build($item, $settings, $aiContent);

        // Kolekcje: utwórz/dopasuj na podstawie kategorii z pliku
        $collectionIds = [];
        if ($settings->create_collections && ($content['category_raw'] ?? '') !== '') {
            try {
                $collectionIds[] = $this->shopify->ensureCollection($this->collectionName($content['category_raw']));
            } catch (Throwable $e) {
                // brak kolekcji nie blokuje tworzenia produktu
            }
        }

        // Taksonomia Shopify — AI wybiera trafną kategorię z listy kandydatów.
        $categoryId = null;
        if ($settings->auto_taxonomy) {
            $taxQuery = ($aiContent['taxonomy_query'] ?? null)
                ?: ($content['category_raw'] ?? '')
                ?: $content['title'];
            $candidates = $this->shopify->taxonomyCandidates($taxQuery);
            if ($candidates !== []) {
                $categoryId = $this->ai->isConfigured()
                    ? $this->ai->pickCategory($content['title'], $content['body_html'], $candidates)
                    : ($candidates[0]['id'] ?? null);
            }
        }

        $created = $this->shopify->createProduct([
            'title' => $content['title'],
            'body_html' => $content['body_html'],
            'vendor' => 'NELHOME.pl',
            'supplier' => self::SUPPLIER,
            'product_type' => $content['product_type'],
            'tags' => $content['tags'],
            'status' => $content['status'],
            'sku' => $item['sku'],
            'barcode' => $item['ean'] ?? null,
            'price' => $shopPrice ?? 0.0,
            'compare_at_price' => null,
            'inventory' => (int) ($item['stock'] ?? 0),
            'images' => $item['images'] ?? [],
            'category_id' => $categoryId,
            'seo_title' => $settings->save_seo_meta ? ($content['seo_title'] ?? null) : null,
            'seo_description' => $settings->save_seo_meta ? ($content['seo_description'] ?? null) : null,
            'collection_ids' => $collectionIds,
        ]);

        $created['status'] = $content['status'];

        // Publikacja na kanałach sprzedaży (Online Store itd.) — produkt ACTIVE
        // musi być jawnie opublikowany, inaczej nie pojawi się w sklepie.
        if ($content['status'] === 'ACTIVE') {
            try {
                $channelNames = array_filter(array_map('trim', explode(',', (string) ($settings->sales_channels ?? ''))));
                $publicationIds = $this->shopify->resolvePublicationIds($channelNames);
                $this->shopify->publishProduct($created['product_id'], $publicationIds);
            } catch (Throwable $e) {
                // publikacja nieudana nie może zniweczyć całego produktu
            }
        }

        return $created;
    }

    /**
     * Produkt dopasowany do pliku Songmics, ale bez ukrytego oznaczenia dostawcy
     * (np. utworzony przed wprowadzeniem oznaczeń) — dopisujemy oznaczenie raz na produkt.
     * Błąd oznaczania nie przerywa synchronizacji.
     */
    private function ensureSupplierMark(?array $variant, bool $dryRun, array &$counters): void
    {
        $productId = $variant['product_id'] ?? null;
        if ($productId === null || ($variant['supplier'] ?? null) !== null) {
            return;
        }
        $counters['_supplier_seen'] ??= [];
        if (isset($counters['_supplier_seen'][$productId])) {
            return;
        }
        $counters['_supplier_seen'][$productId] = true;

        if ($dryRun) {
            $counters['supplier_marked'] = ($counters['supplier_marked'] ?? 0) + 1;

            return;
        }

        try {
            $this->shopify->setProductSupplier($productId, self::SUPPLIER);
            $counters['supplier_marked'] = ($counters['supplier_marked'] ?? 0) + 1;
        } catch (Throwable) {
            $counters['supplier_mark_errors'] = ($counters['supplier_mark_errors'] ?? 0) + 1;
        }
    }

    /** Wyciąga czytelną nazwę kolekcji z kategorii pliku (ostatni segment ścieżki). */
    private function collectionName(string $category): string
    {
        $segments = preg_split('/[>\/|]+/', $category) ?: [$category];
        $name = trim((string) end($segments));

        return $name !== '' ? $name : 'Pozostałe';
    }

    /**
     * Indeks EAN → produkty, żeby nie włączyć duplikatu (ten sam towar pod innym SKU).
     *
     * @param array<int, array<string, mixed>> $variants
     */
    private function buildActivationIndex(array $variants): void
    {
        $this->barcodeIndex = [];
        $this->activatedBarcodes = [];
        $this->activatedProducts = [];
        foreach ($variants as $v) {
            $barcode = $v['barcode'] ?? null;
            if ($barcode !== null && $barcode !== '' && ($v['product_id'] ?? null) !== null) {
                $this->barcodeIndex[$barcode][$v['product_id']] = strtoupper((string) ($v['status'] ?? ''));
            }
        }
    }

    /**
     * Czy szkic Songmics włączyć do sprzedaży?
     * Zwraca null (nie dotyczy), 'activate' albo 'activate_skipped_*' (powód pominięcia).
     *
     * Reguła (ustalenie 16.12.2026): produkt w wersji roboczej, który ma w pliku Songmics
     * więcej sztuk niż próg (domyślnie > 3), staje się aktywny i trafia na kanały sprzedaży.
     * Zarchiwizowane i aktywne nie są ruszane.
     */
    private function activationDecision(SyncSetting $settings, ?array $variant, array $item): ?string
    {
        if (! ($settings->auto_activate_drafts ?? false) || $variant === null) {
            return null;
        }
        if (strtoupper((string) ($variant['status'] ?? '')) !== 'DRAFT') {
            return null;
        }
        $productId = $variant['product_id'] ?? null;
        if ($productId === null || isset($this->activatedProducts[$productId])) {
            return null;
        }
        $threshold = (int) ($settings->auto_activate_above ?? 3);
        if ((int) ($item['stock'] ?? 0) <= $threshold) {
            return null;
        }
        if (($variant['has_image'] ?? null) === false) {
            return 'activate_skipped_no_image';
        }

        $barcode = $variant['barcode'] ?? null;
        if ($barcode !== null && $barcode !== '') {
            if (isset($this->activatedBarcodes[$barcode])) {
                return 'activate_skipped_duplicate';
            }
            foreach ($this->barcodeIndex[$barcode] ?? [] as $otherId => $otherStatus) {
                if ($otherId !== $productId && $otherStatus === 'ACTIVE') {
                    return 'activate_skipped_duplicate';
                }
            }
            $this->activatedBarcodes[$barcode] = true;
        }
        $this->activatedProducts[$productId] = true;

        return 'activate';
    }

    /** Ustawia produkt jako ACTIVE i publikuje w kanałach sprzedaży z ustawień (puste = wszystkie). */
    private function activateProduct(SyncSetting $settings, string $productId): void
    {
        $this->shopify->setProductStatus($productId, 'ACTIVE');

        $channelNames = array_filter(array_map('trim', explode(',', (string) ($settings->sales_channels ?? ''))));
        $publicationIds = $this->shopify->resolvePublicationIds($channelNames);
        if ($publicationIds === []) {
            throw new RuntimeException('Produkt włączony, ale nie znaleziono kanałów sprzedaży (uprawnienie read_publications?) — nieopublikowany.');
        }
        $this->shopify->publishProduct($productId, $publicationIds);
    }

    private function processMissingProduct(SyncRun $run, SyncSetting $settings, array $variant, bool $dryRun, array &$counters): void
    {
        $sku = $variant['sku'];
        $action = 'none';
        $executed = false;
        $error = null;
        $stockAfter = null;

        $tracker = MissingProduct::firstOrCreate(
            ['sku' => $sku],
            [
                'shopify_product_id' => $variant['product_id'],
                'first_missing_date' => today(),
                'last_missing_date' => today(),
            ],
        );
        $tracker->update(['last_missing_date' => today()]);

        // Zerowanie stanu: gdy włączone i produkt ma jeszcze stan > 0.
        $needsZeroing = $settings->set_stock_zero_for_missing
            && ($variant['inventory_quantity'] ?? 0) > 0;

        // Draftowanie: gdy włączone i produkt nie jest jeszcze draftem.
        $currentStatus = strtoupper((string) ($variant['status'] ?? ''));
        $needsDrafting = ($settings->draft_missing_products ?? false)
            && $currentStatus !== 'DRAFT'
            && ($variant['product_id'] ?? null);

        if ($needsZeroing || $needsDrafting) {
            $actions = [];
            if (! $dryRun) {
                try {
                    if ($needsZeroing && $variant['inventory_item_id']) {
                        $this->shopify->setInventoryQuantity($variant['inventory_item_id'], 0, null);
                        $tracker->update(['stock_zeroed' => true]);
                        $stockAfter = 0;
                        $counters['set_stock_zero'] = ($counters['set_stock_zero'] ?? 0) + 1;
                        $actions[] = 'zero';
                    }
                    if ($needsDrafting) {
                        $this->shopify->setProductStatus($variant['product_id'], 'DRAFT');
                        $counters['drafted_missing'] = ($counters['drafted_missing'] ?? 0) + 1;
                        $actions[] = 'draft';
                    }
                    $executed = $actions !== [];
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                    $counters['errors']++;
                }
            } else {
                if ($needsZeroing) {
                    $stockAfter = 0;
                    $counters['set_stock_zero'] = ($counters['set_stock_zero'] ?? 0) + 1;
                    $actions[] = 'zero';
                }
                if ($needsDrafting) {
                    $counters['drafted_missing'] = ($counters['drafted_missing'] ?? 0) + 1;
                    $actions[] = 'draft';
                }
            }
            $action = $actions === [] ? 'none' : implode('+', $actions);
        }

        SyncProduct::create([
            'sync_run_id' => $run->id,
            'sku' => $sku,
            'ean' => $variant['barcode'] ?? null,
            'title' => $variant['product_title'] ?? null,
            'shopify_stock_before' => $variant['inventory_quantity'] ?? null,
            'shopify_stock_after' => $stockAfter,
            'shopify_price_before' => $variant['price'] ?? null,
            'comparison_status' => 'missing_from_csv',
            'shopify_product_id' => $variant['product_id'],
            'shopify_variant_id' => $variant['variant_id'],
            'shopify_inventory_item_id' => $variant['inventory_item_id'] ?? null,
            'action' => $action,
            'executed' => $executed,
            'error_message' => $error,
        ]);
    }

    private function downloadCsv(string $url): string
    {
        $response = Http::timeout((int) config('neltools.songmics.download_timeout', 120))
            ->retry(2, 3000)
            ->get($url);

        if ($response->failed()) {
            throw new RuntimeException("Nie udało się pobrać CSV (HTTP {$response->status()}) z: {$url}");
        }

        $path = tempnam(sys_get_temp_dir(), 'songmics_');
        file_put_contents($path, $response->body());

        return $path;
    }
}
