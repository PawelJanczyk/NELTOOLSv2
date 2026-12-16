<?php

namespace App\Services\DropXl;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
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
    /** Kategorie trzymamy do 4. poziomu (np. Meble > Łóżka i akcesoria > Łóżka i ramy łóżek > …). */
    public const MAX_LEVEL = 4;

    private const UPSERT_BATCH = 300;

    public function __construct(private readonly DropXlFeedReader $reader)
    {
    }

    /** Przebieg „w toku” bez żadnego postępu przez tyle minut uznajemy za przerwany (np. serwer zabił proces). */
    public const STALE_MINUTES = 20;

    /** Klucz w pamięci podręcznej: kiedy harmonogram (cron schedule:run) ostatnio działał. */
    public const SCHEDULER_KEY = 'neltools:scheduler_last_seen';

    /** Co ile wierszy zapisujemy postęp w bazie. */
    private const PROGRESS_EVERY = 5000;

    public function isConfigured(): bool
    {
        return (bool) DropxlSetting::current()->feedUrl();
    }

    /** Zlecenie synchronizacji z panelu — wykona ją harmonogram w ciągu ok. minuty. */
    public function requestSync(): DropxlCatalogRun
    {
        $this->failStaleRuns();
        $active = DropxlCatalogRun::whereIn('status', ['queued', 'running'])->latest('id')->first();

        return $active ?? DropxlCatalogRun::create(['status' => 'queued', 'source' => 'panel']);
    }

    /** Wykonuje zlecenie z panelu, jeśli czeka. Zwraca null, gdy nie ma nic do zrobienia. */
    public function runQueued(?callable $log = null): ?DropxlCatalogRun
    {
        $this->failStaleRuns();
        $run = DropxlCatalogRun::where('status', 'queued')->oldest('id')->first();
        if ($run === null || $this->isRunning()) {
            return null; // nic nie czeka albo inna synchronizacja właśnie trwa (zlecenie poczeka)
        }

        // Atomowe „zajęcie” zlecenia — gdy jednocześnie ruszy harmonogram i proces z przycisku,
        // wykona je tylko jeden z nich.
        $claimed = DropxlCatalogRun::whereKey($run->id)->where('status', 'queued')
            ->update(['status' => 'running', 'stage' => 'pobieranie', 'started_at' => now(), 'error_message' => null]);
        if ($claimed !== 1) {
            return null;
        }

        return $this->refreshFromFeed($log, $run->refresh());
    }

    /**
     * Uruchamia `php artisan dropxl:catalog --queued` jako osobny proces w tle,
     * żeby synchronizacja ruszyła od razu po kliknięciu (bez czekania na harmonogram).
     * Zwraca false, gdy serwer na to nie pozwala — wtedy zlecenie podejmie harmonogram.
     */
    public function launchInBackground(string $command = 'dropxl:catalog --queued', string $logName = 'dropxl-sync.log'): bool
    {
        if (! config('neltools.dropxl.background_launch', true) || app()->runningUnitTests()) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (! function_exists('exec') || in_array('exec', $disabled, true)) {
            return false;
        }

        $php = $this->phpBinary();
        $log = storage_path('logs/'.$logName);
        $cmd = sprintf('cd %s && nohup %s artisan %s >> %s 2>&1 &',
            escapeshellarg(base_path()), escapeshellarg($php), $command, escapeshellarg($log));

        try {
            exec($cmd, $out, $code);
        } catch (Throwable) {
            return false;
        }

        return $code === 0;
    }

    /** PHP w wersji konsolowej (pod serwerem WWW PHP_BINARY wskazuje często na php-fpm/lsphp). */
    public function phpBinary(): string
    {
        $configured = (string) config('neltools.dropxl.php_binary');
        if ($configured !== '') {
            return $configured;
        }
        if (PHP_BINARY !== '' && preg_match('/^php[\d.]*$/', basename(PHP_BINARY))) {
            return PHP_BINARY;
        }
        $versioned = PHP_BINDIR.'/php';

        return is_executable($versioned) ? $versioned : 'php';
    }

    /** Harmonogram zapisuje znak życia co minutę; null = nigdy nie działał. */
    public function schedulerLastSeen(): ?\Illuminate\Support\Carbon
    {
        try {
            $ts = \Illuminate\Support\Facades\Cache::get(self::SCHEDULER_KEY);
        } catch (Throwable) {
            return null;
        }

        return $ts ? \Illuminate\Support\Carbon::createFromTimestamp((int) $ts) : null;
    }

    public function schedulerWorks(): bool
    {
        $seen = $this->schedulerLastSeen();

        return $seen !== null && $seen->gt(now()->subMinutes(3));
    }

    /** Przerywa zlecenie lub trwającą synchronizację (proces sam się zatrzyma przy najbliższym zapisie postępu). */
    public function cancel(): int
    {
        return DropxlCatalogRun::whereIn('status', ['queued', 'running'])
            ->update(['status' => 'cancelled', 'error_message' => 'Anulowano w panelu.', 'finished_at' => now()]);
    }

    /** Dane do paska postępu (odpytywane przez panel co kilka sekund). */
    public function progress(?DropxlCatalogRun $run): array
    {
        if ($run === null) {
            return ['status' => 'none'];
        }
        $expected = $run->rows_expected ?: (int) (DropxlCatalogRun::where('status', 'completed')->latest('id')->value('rows_total') ?: 430000);

        // Pobieranie pliku = 0–15%, czytanie = 15–98%, zapis kategorii = 98–100%.
        $pct = match (true) {
            $run->status === 'completed' => 100,
            $run->stage === 'pobieranie' => $run->bytes_total > 0 ? 15 * $run->bytes_done / $run->bytes_total : 0,
            $run->stage === 'czytanie' => 15 + 83 * min(1, $run->rows_total / max(1, $expected)),
            $run->stage === 'kategorie' => 98,
            default => 0,
        };
        $stageLabel = match ($run->stage) {
            'pobieranie' => 'Pobieranie pliku z DropXL',
            'czytanie' => 'Czytanie produktów',
            'kategorie' => 'Zapisywanie kategorii',
            default => null,
        };

        return [
            'id' => $run->id,
            'status' => $run->status,
            'stage' => $run->stage,
            'stage_label' => $stageLabel,
            'percent' => (int) floor($pct),
            'bytes_done_mb' => round($run->bytes_done / 1048576, 1),
            'bytes_total_mb' => round($run->bytes_total / 1048576, 1),
            'rows' => (int) $run->rows_total,
            'rows_expected' => $expected,
            'stored' => (int) $run->products_stored,
            'started_at' => $run->started_at?->format('H:i:s'),
            'elapsed_seconds' => $run->started_at ? (int) $run->started_at->diffInSeconds(now(), true) : 0,
            'queued_seconds' => $run->status === 'queued' ? (int) $run->created_at->diffInSeconds(now(), true) : 0,
            'updated_seconds_ago' => (int) $run->updated_at->diffInSeconds(now(), true),
            'error' => in_array($run->status, ['failed', 'cancelled'], true) ? $run->error_message : null,
            'scheduler_ok' => $this->schedulerWorks(),
        ];
    }

    public function isRunning(): bool
    {
        return DropxlCatalogRun::where('status', 'running')->exists();
    }

    public function failStaleRuns(): void
    {
        DropxlCatalogRun::where('status', 'running')
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'failed', 'error_message' => 'Przerwane — brak postępu przez ponad '.self::STALE_MINUTES.' min (serwer prawdopodobnie zatrzymał proces). Sprawdź storage/logs/dropxl-sync.log.', 'finished_at' => now()]);
    }

    /** Pobiera plik z adresu z panelu/.env do pliku tymczasowego i przetwarza go. */
    public function refreshFromFeed(?callable $log = null, ?DropxlCatalogRun $run = null): DropxlCatalogRun
    {
        $url = (string) DropxlSetting::current()->feedUrl();
        if ($url === '') {
            $run?->update(['status' => 'failed', 'error_message' => 'Brak linku do pliku DropXL (Ustawienia źródła w zakładce DropXL).', 'finished_at' => now()]);
            throw new RuntimeException('Brak linku do pliku DropXL — wpisz go w zakładce DropXL albo w .env (DROPXL_FEED_URL).');
        }
        $run?->update(['status' => 'running', 'stage' => 'pobieranie', 'started_at' => $run->started_at ?? now(), 'error_message' => null]);

        $path = tempnam(sys_get_temp_dir(), 'dropxl_').'.zip';
        $log && $log('Pobieranie katalogu DropXL…');
        $lastSave = 0.0;
        try {
            $response = Http::timeout((int) config('neltools.dropxl.download_timeout', 900))
                ->retry(2, 5000, throw: false)
                ->withOptions(['progress' => function ($total, $done) use ($run, &$lastSave): void {
                    // zapis postępu najwyżej co 2 sekundy
                    if ($run === null || microtime(true) - $lastSave < 2) {
                        return;
                    }
                    $lastSave = microtime(true);
                    if (DropxlCatalogRun::whereKey($run->id)->value('status') === 'cancelled') {
                        throw new RuntimeException('Anulowano w panelu.');
                    }
                    $run->update(['bytes_done' => (int) $done, 'bytes_total' => (int) $total]);
                }])
                ->sink($path)
                ->get($url);
            if ($response->failed()) {
                throw new RuntimeException("Nie udało się pobrać katalogu DropXL (HTTP {$response->status()}).");
            }
            $log && $log('Pobrano '.number_format(filesize($path) / 1024 / 1024, 1).' MB.');
            $run?->update(['bytes_done' => filesize($path), 'bytes_total' => filesize($path)]);

            // Do historii zapisujemy samą nazwę pliku — pełny link zawiera prywatny klucz.
            return $this->processFile($path, basename((string) parse_url($url, PHP_URL_PATH)), $log, $run);
        } catch (Throwable $e) {
            if ($run !== null && $run->fresh()?->status === 'running') {
                $run->update(['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            }
            throw $e;
        } finally {
            @unlink($path);
        }
    }

    public function processFile(string $path, ?string $sourceLabel = null, ?callable $log = null, ?DropxlCatalogRun $run = null): DropxlCatalogRun
    {
        $expected = (int) (DropxlCatalogRun::where('status', 'completed')->latest('id')->value('rows_total') ?: 0);
        $attrs = ['status' => 'running', 'stage' => 'czytanie', 'rows_expected' => $expected,
            'source' => $sourceLabel ?? basename($path), 'error_message' => null];
        if ($run !== null) {
            $run->update($attrs + ['started_at' => $run->started_at ?? now()]);
        } else {
            $run = DropxlCatalogRun::create($attrs + ['started_at' => now()]);
        }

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

                if ($rows % self::PROGRESS_EVERY === 0) {
                    if (DropxlCatalogRun::whereKey($run->id)->value('status') === 'cancelled') {
                        throw new RuntimeException('Anulowano w panelu.');
                    }
                    $run->update(['rows_total' => $rows, 'products_stored' => $stored]); // postęp widoczny w panelu
                    if ($rows % 25000 === 0) {
                        $log && $log("  przeczytano {$rows} wierszy, zapisano {$stored}…");
                    }
                }
            }
            $stored += $this->flush($batch);

            $run->update(['stage' => 'kategorie', 'rows_total' => $rows, 'products_stored' => $stored]);
            $this->saveCategories($stats);

            // Produkty, których nie ma już w pliku albo w wybranych kategoriach — usuwamy z lokalnej kopii
            // (to tylko podręczny katalog; nic nie dzieje się w Shopify).
            DropxlProduct::where(function ($q) use ($run): void {
                $q->whereNull('catalog_run_id')->orWhere('catalog_run_id', '!=', $run->id);
            })->delete();

            $run->update([
                'status' => 'completed',
                'stage' => null,
                'rows_total' => $rows,
                'rows_skipped' => $this->reader->skipped,
                'categories_total' => count($stats),
                'products_stored' => $stored,
                'finished_at' => now(),
            ]);
            $log && $log("Gotowe: {$rows} produktów w pliku, ".count($stats)." kategorii, zapisano {$stored} z wybranych kategorii.");

            return $run->refresh();
        } catch (Throwable $e) {
            if ($run->fresh()?->status !== 'cancelled') {
                $run->update(['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            }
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
            'gpsr_url' => $row['gpsr_url'] ?? null,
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
