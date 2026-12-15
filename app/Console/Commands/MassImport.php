<?php

namespace App\Console\Commands;

use App\Models\ImportQueue;
use App\Models\SyncSetting;
use App\Services\PriceCalculator;
use App\Services\ShopifyClient;
use App\Services\SongmicsCsvParser;
use App\Services\ProductMatcher;
use App\Services\SongmicsSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class MassImport extends Command
{
    protected $signature = 'songmics:mass-import
        {--prepare : Zbuduj kolejkę z aktualnego CSV (produkty nowe, których nie ma w sklepie)}
        {--batch=300 : Ile produktów przetworzyć w tym uruchomieniu}
        {--status : Pokaż postęp kolejki i zakończ}
        {--reset : Wyczyść całą kolejkę (zaczynasz od nowa)}
        {--retry-failed : Oznacz nieudane jako pending, by spróbować ponownie}';

    protected $description = 'Masowy import nowych produktów partiami, z wznawianiem po przerwaniu';

    public function handle(
        SongmicsCsvParser $parser,
        ProductMatcher $matcher,
        ShopifyClient $shopify,
        PriceCalculator $calculator,
        SongmicsSyncService $sync,
    ): int {
        if ($this->option('status')) {
            return $this->showStatus();
        }

        if ($this->option('reset')) {
            if ($this->confirm('Na pewno wyczyścić całą kolejkę importu?')) {
                ImportQueue::truncate();
                $this->info('Kolejka wyczyszczona.');
            }

            return self::SUCCESS;
        }

        if ($this->option('retry-failed')) {
            $n = ImportQueue::where('status', 'failed')->update(['status' => 'pending']);
            $this->info("Oznaczono {$n} nieudanych jako do ponowienia.");

            return self::SUCCESS;
        }

        if ($this->option('prepare')) {
            return $this->prepareQueue($parser, $matcher, $shopify);
        }

        return $this->processBatch($shopify, $calculator, $sync);
    }

    private function showStatus(): int
    {
        $counts = ImportQueue::selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $total = ImportQueue::count();

        $this->info("Kolejka importu — łącznie: {$total}");
        $this->table(['Status', 'Liczba'], [
            ['pending (czeka)', $counts['pending'] ?? 0],
            ['done (gotowe)', $counts['done'] ?? 0],
            ['failed (błąd)', $counts['failed'] ?? 0],
            ['processing', $counts['processing'] ?? 0],
            ['skipped', $counts['skipped'] ?? 0],
        ]);

        $done = $counts['done'] ?? 0;
        if ($total > 0) {
            $pct = round($done / $total * 100, 1);
            $this->line("Postęp: {$done}/{$total} ({$pct}%)");
        }

        return self::SUCCESS;
    }

    private function prepareQueue(SongmicsCsvParser $parser, ProductMatcher $matcher, ShopifyClient $shopify): int
    {
        $settings = SyncSetting::current();

        if (ImportQueue::where('status', 'pending')->exists()) {
            $this->warn('Kolejka już zawiera produkty do przetworzenia. Użyj --reset, aby zacząć od nowa, albo po prostu uruchom import bez --prepare.');

            return self::SUCCESS;
        }

        $this->line('Pobieranie CSV…');
        $response = Http::timeout(180)->get($settings->csv_url);
        if ($response->failed()) {
            $this->error('Nie udało się pobrać CSV.');

            return self::FAILURE;
        }
        $path = tempnam(sys_get_temp_dir(), 'massimport_');
        file_put_contents($path, $response->body());

        try {
            $this->line('Parsowanie…');
            $parsed = $parser->parseFile($path);

            $this->line('Pobieranie produktów z Shopify (aby pominąć istniejące)…');
            $variants = $shopify->fetchAllVariants();

            $this->line('Porównywanie…');
            $result = $matcher->match($parsed['products'], $variants, $settings->excludedVendorsNormalized(), \App\Services\SongmicsSyncService::SUPPLIER);

            // do kolejki trafiają tylko produkty NOWE (nie ma ich w sklepie)
            $queued = 0;
            foreach ($result['matched'] as $item) {
                if (! in_array($item['comparison_status'], ['new', 'no_stock'], true)) {
                    continue;
                }
                ImportQueue::updateOrCreate(
                    ['sku' => $item['sku']],
                    ['product_data' => $item, 'status' => 'pending', 'attempts' => 0, 'error_message' => null],
                );
                $queued++;
            }

            $this->info("Do kolejki dodano {$queued} nowych produktów.");
            $this->line('Uruchom import: php artisan songmics:mass-import --batch=300');

            return self::SUCCESS;
        } finally {
            @unlink($path);
        }
    }

    private function processBatch(ShopifyClient $shopify, PriceCalculator $calculator, SongmicsSyncService $sync): int
    {
        if (! $shopify->writesEnabled()) {
            $this->error('Zapisy do Shopify są wyłączone (SHOPIFY_ENABLE_WRITES=false). Włącz je w .env, aby importować.');

            return self::FAILURE;
        }

        $settings = SyncSetting::current();
        $batch = (int) $this->option('batch');

        $pending = ImportQueue::where('status', 'pending')->limit($batch)->get();
        if ($pending->isEmpty()) {
            $this->info('Brak produktów do przetworzenia. Kolejka pusta lub wszystko gotowe.');
            $this->showStatus();

            return self::SUCCESS;
        }

        $this->info('Przetwarzam '.$pending->count().' produktów (partia '.$batch.')…');
        $bar = $this->output->createProgressBar($pending->count());
        $bar->start();

        $counters = ['created' => 0, 'errors' => 0, 'ai_input' => 0, 'ai_output' => 0, 'ai_errors' => 0];
        $ok = 0;
        $fail = 0;

        foreach ($pending as $row) {
            $row->update(['status' => 'processing', 'attempts' => $row->attempts + 1]);
            $item = $row->product_data;

            try {
                $price = $item['price'] ?? null;
                $shopPrice = $price !== null ? $calculator->shopPrice(
                    $price,
                    $settings->supplier_discount_percent,
                    $settings->margin_percent,
                    $settings->rounding_mode,
                ) : null;

                $created = $sync->createSingleProduct($item, $settings, $shopPrice, $counters);

                $row->update([
                    'status' => 'done',
                    'shopify_product_id' => $created['product_id'],
                    'created_status' => $created['status'],
                    'processed_at' => now(),
                    'error_message' => null,
                ]);
                $ok++;
            } catch (Throwable $e) {
                $row->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                    'processed_at' => now(),
                ]);
                $fail++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $cost = app(\App\Services\AiContentService::class)->costFromUsagePln($counters['ai_input'] ?? 0, $counters['ai_output'] ?? 0);
        $this->info("Partia zakończona. Utworzono: {$ok}, błędy: {$fail}. Koszt AI tej partii: ~".number_format($cost, 2).' zł');

        $remaining = ImportQueue::where('status', 'pending')->count();
        if ($remaining > 0) {
            $this->line("Pozostało w kolejce: {$remaining}. Uruchom ponownie, aby przetworzyć kolejną partię.");
        } else {
            $this->info('🎉 Cała kolejka przetworzona!');
        }

        return self::SUCCESS;
    }
}
