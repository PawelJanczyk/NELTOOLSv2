<?php

namespace App\Services\DropXl;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Pobranie katalogu DropXL:
 *   plik ZIP z feed.vidaxl.io → odczyt strumieniowy → drzewo kategorii z licznikami
 *   → zapis produktów TYLKO z wybranych kategorii.
 *
 * Nic nie wysyła do Shopify. Uruchamiane z konsoli/crona (plik ma ~2,4 GB po rozpakowaniu).
 */
class DropXlCatalogService
{
    /** Kategorie trzymamy do 3. poziomu — tyle wystarcza do wyboru asortymentu. */
    public const MAX_LEVEL = 3;

    private const UPSERT_BATCH = 300;

    public function __construct(private readonly DropXlFeedReader $reader)
    {
    }

    public function isConfigured(): bool
    {
        return (bool) config('neltools.dropxl.feed_url');
    }

    /** Pobiera plik z adresu w .env do pliku tymczasowego i przetwarza go. */
    public function refreshFromFeed(?callable $log = null): DropxlCatalogRun
    {
        $url = (string) config('neltools.dropxl.feed_url');
        if ($url === '') {
            throw new RuntimeException('Brak DROPXL_FEED_URL w pliku .env.');
        }

        $path = tempnam(sys_get_temp_dir(), 'dropxl_').'.zip';
        $log && $log('Pobieranie katalogu DropXL…');
        try {
            $response = Http::timeout((int) config('neltools.dropxl.download_timeout', 900))
                ->retry(2, 5000)
                ->sink($path)
                ->get($url);
            if ($response->failed()) {
                throw new RuntimeException("Nie udało się pobrać katalogu DropXL (HTTP {$response->status()}).");
            }
            $log && $log('Pobrano '.number_format(filesize($path) / 1024 / 1024, 1).' MB.');

            // Do historii zapisujemy samą nazwę pliku — pełny link zawiera prywatny klucz.
            return $this->processFile($path, basename((string) parse_url($url, PHP_URL_PATH)), $log);
        } finally {
            @unlink($path);
        }
    }

    public function processFile(string $path, ?string $sourceLabel = null, ?callable $log = null): DropxlCatalogRun
    {
        $run = DropxlCatalogRun::create([
            'status' => 'running',
            'source' => $sourceLabel ?? basename($path),
            'started_at' => now(),
        ]);

        try {
            $selected = DropxlCategory::where('selected', true)->pluck('path')->flip()->all();
            $stats = [];      // path => [count, in_stock, min, max, level, parent, name]
            $batch = [];
            $rows = 0;
            $stored = 0;

            foreach ($this->reader->rows($path) as $row) {
                $rows++;
                $paths = $this->ancestorPaths($row['category_path']);
                $isSelected = false;

                foreach ($paths as $level => $p) {
                    $s = &$stats[$p];
                    if ($s === null) {
                        $s = [0, 0, null, null, $level, $level > 1 ? $paths[$level - 1] : null, $this->lastSegment($p)];
                    }
                    $s[0]++;
                    if ($row['stock'] > 0) {
                        $s[1]++;
                    }
                    if ($row['b2b_price'] !== null) {
                        $s[2] = $s[2] === null ? $row['b2b_price'] : min($s[2], $row['b2b_price']);
                        $s[3] = $s[3] === null ? $row['b2b_price'] : max($s[3], $row['b2b_price']);
                    }
                    unset($s);
                    if (isset($selected[$p])) {
                        $isSelected = true;
                    }
                }

                if ($isSelected) {
                    $batch[] = $this->productRecord($row, $run->id);
                    if (count($batch) >= self::UPSERT_BATCH) {
                        $stored += $this->flush($batch);
                        $batch = [];
                    }
                }

                if ($log && $rows % 50000 === 0) {
                    $log("  przeczytano {$rows} wierszy…");
                }
            }
            $stored += $this->flush($batch);

            $this->saveCategories($stats);

            // Produkty, których nie ma już w pliku albo w wybranych kategoriach — usuwamy z lokalnej kopii
            // (to tylko podręczny katalog; nic nie dzieje się w Shopify).
            DropxlProduct::where(function ($q) use ($run): void {
                $q->whereNull('catalog_run_id')->orWhere('catalog_run_id', '!=', $run->id);
            })->delete();

            $run->update([
                'status' => 'completed',
                'rows_total' => $rows,
                'rows_skipped' => $this->reader->skipped,
                'categories_total' => count($stats),
                'products_stored' => $stored,
                'finished_at' => now(),
            ]);
            $log && $log("Gotowe: {$rows} produktów w pliku, ".count($stats)." kategorii, zapisano {$stored} z wybranych kategorii.");

            return $run->refresh();
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            throw $e;
        }
    }

    /**
     * "A > B > C > D" → [1 => "A", 2 => "A > B", 3 => "A > B > C"]
     *
     * @return array<int, string>
     */
    public function ancestorPaths(string $categoryPath): array
    {
        $parts = explode(' > ', $categoryPath);
        $out = [];
        $acc = [];
        foreach (array_slice($parts, 0, self::MAX_LEVEL) as $i => $part) {
            $acc[] = $part;
            $out[$i + 1] = implode(' > ', $acc);
        }

        return $out;
    }

    private function lastSegment(string $path): string
    {
        $pos = strrpos($path, ' > ');

        return $pos === false ? $path : substr($path, $pos + 3);
    }

    private function productRecord(array $row, int $runId): array
    {
        $now = now();

        return [
            'sku' => mb_substr($row['sku'], 0, 64),
            'ean' => $row['ean'] ? mb_substr($row['ean'], 0, 32) : null,
            'title' => mb_substr($row['title'], 0, 500),
            'category_path' => mb_substr($row['category_path'], 0, 500),
            'google_category_id' => $row['google_category_id'] ? mb_substr($row['google_category_id'], 0, 16) : null,
            'brand' => $row['brand'] ? mb_substr($row['brand'], 0, 100) : null,
            'stock' => $row['stock'],
            'b2b_price' => $row['b2b_price'],
            'webshop_price' => $row['webshop_price'],
            'parcel_or_pallet' => $row['parcel_or_pallet'] ? mb_substr($row['parcel_or_pallet'], 0, 16) : null,
            'packages' => $row['packages'],
            'weight' => $row['weight'],
            'color' => $row['color'] ? mb_substr($row['color'], 0, 100) : null,
            'size' => $row['size'],
            'delivery_days' => $row['delivery_days'],
            'images' => json_encode($row['images'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'description_html' => $row['description_html'],
            'properties_html' => $row['properties_html'],
            'link' => $row['link'],
            'catalog_run_id' => $runId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function flush(array $batch): int
    {
        if ($batch === []) {
            return 0;
        }
        // Zduplikowane SKU w jednej partii — zostaje ostatnie wystąpienie.
        $batch = array_values(array_column($batch, null, 'sku'));
        $columns = array_values(array_diff(array_keys($batch[0]), ['sku', 'created_at']));
        DropxlProduct::upsert($batch, ['sku'], $columns);

        return count($batch);
    }

    /** @param array<string, array> $stats */
    private function saveCategories(array $stats): void
    {
        DB::transaction(function () use ($stats): void {
            // Kategorie nieobecne w pliku: liczniki na 0 (wybór zostaje, gdyby wróciły).
            DropxlCategory::query()->update(['product_count' => 0, 'in_stock_count' => 0]);

            $now = now();
            $records = [];
            foreach ($stats as $path => [$count, $inStock, $min, $max, $level, $parent, $name]) {
                $records[] = [
                    'path' => mb_substr($path, 0, 500),
                    'parent_path' => $parent !== null ? mb_substr($parent, 0, 500) : null,
                    'name' => mb_substr($name, 0, 255),
                    'level' => $level,
                    'product_count' => $count,
                    'in_stock_count' => $inStock,
                    'min_b2b_price' => $min,
                    'max_b2b_price' => $max,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($records, 500) as $chunk) {
                DropxlCategory::upsert($chunk, ['path'], [
                    'parent_path', 'name', 'level', 'product_count', 'in_stock_count',
                    'min_b2b_price', 'max_b2b_price', 'updated_at',
                ]);
            }
        });
    }
}
