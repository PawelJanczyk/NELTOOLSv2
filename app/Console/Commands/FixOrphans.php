<?php

namespace App\Console\Commands;

use App\Models\SyncSetting;
use App\Services\ProductMatcher;
use App\Services\ShopifyClient;
use App\Services\SongmicsCsvParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class FixOrphans extends Command
{
    protected $signature = 'songmics:fix-orphans
        {--zero-stock : Wyzeruj stan magazynowy sierot (domyślnie włączone)}
        {--draft : Dodatkowo ustaw sieroty jako wersja robocza (znikają ze sklepu)}
        {--dry : Tylko podgląd — nic nie zmienia}
        {--batch=1000 : Ile produktów przetworzyć}';

    protected $description = 'Naprawia produkty znikłe z pliku (sieroty): zeruje stan i opcjonalnie ustawia jako draft';

    public function handle(SongmicsCsvParser $parser, ProductMatcher $matcher, ShopifyClient $shopify): int
    {
        $settings = SyncSetting::current();
        $dry = $this->option('dry');
        // Zerowanie stanu jest DOMYŚLNE dla sierot (zawsze chcemy zdjąć stan niedostępnego towaru).
        // --draft dodatkowo chowa produkt. Wcześniej --draft błędnie wyłączał zerowanie.
        $draft = $this->option('draft');
        $zeroStock = true;

        if (! $dry && ! $shopify->writesEnabled()) {
            $this->error('Zapisy wyłączone (SHOPIFY_ENABLE_WRITES=false). Użyj --dry do podglądu.');

            return self::FAILURE;
        }

        $this->line('Pobieranie CSV…');
        $response = Http::timeout(180)->get($settings->csv_url);
        if ($response->failed()) {
            $this->error('Nie udało się pobrać CSV.');

            return self::FAILURE;
        }
        $path = tempnam(sys_get_temp_dir(), 'orphans_');
        file_put_contents($path, $response->body());

        try {
            $this->line('Parsowanie i porównywanie ze sklepem…');
            $parsed = $parser->parseFile($path);
            $variants = $shopify->fetchAllVariants();
            $result = $matcher->match($parsed['products'], $variants, $settings->excludedVendorsNormalized(), \App\Services\SongmicsSyncService::SUPPLIER);

            $orphans = $result['missing_from_csv'] ?? [];
            // tylko te, które mają jeszcze stan > 0 (jest co zerować) lub chcemy je zdraftować
            $toFix = array_filter($orphans, function ($v) use ($draft) {
                $hasStock = (int) ($v['inventory_quantity'] ?? 0) > 0;

                return $hasStock || $draft;
            });

            $total = count($orphans);
            $fixCount = count($toFix);

            $this->newLine();
            $this->info("Sieroty (produkty znikłe z pliku): {$total}");
            $this->line("Do naprawy w tym uruchomieniu: {$fixCount}");
            $this->line('Akcje: '.($zeroStock ? 'zeruj stan ' : '').($draft ? '+ ustaw draft' : ''));
            if ($dry) {
                $this->warn('TRYB PODGLĄDU — nic nie zostanie zmienione.');
            }
            $this->newLine();

            // podgląd pierwszych 10
            $preview = array_slice(array_values($toFix), 0, 10);
            $rows = [];
            foreach ($preview as $v) {
                $rows[] = [
                    $v['sku'] ?? '?',
                    mb_substr($v['product_title'] ?? '', 0, 40),
                    $v['inventory_quantity'] ?? '?',
                ];
            }
            if ($rows !== []) {
                $this->table(['SKU', 'Tytuł', 'Stan teraz'], $rows);
                if ($fixCount > 10) {
                    $this->line('… i '.($fixCount - 10).' więcej');
                }
            }

            if ($dry) {
                return self::SUCCESS;
            }

            if (! $this->confirm("Wykonać naprawę {$fixCount} produktów?", true)) {
                $this->line('Anulowano.');

                return self::SUCCESS;
            }

            $batch = (int) $this->option('batch');
            $slice = array_slice(array_values($toFix), 0, $batch);

            $bar = $this->output->createProgressBar(count($slice));
            $bar->start();
            $okZero = 0;
            $okDraft = 0;
            $fail = 0;

            foreach ($slice as $v) {
                try {
                    if ($zeroStock && ($v['inventory_item_id'] ?? null) && (int) ($v['inventory_quantity'] ?? 0) > 0) {
                        $shopify->setInventoryQuantity($v['inventory_item_id'], 0, null);
                        $okZero++;
                    }
                    if ($draft && ($v['product_id'] ?? null)) {
                        $shopify->setProductStatus($v['product_id'], 'DRAFT');
                        $okDraft++;
                    }
                } catch (Throwable $e) {
                    $fail++;
                }
                $bar->advance();
            }
            $bar->finish();
            $this->newLine(2);
            $this->info("Wyzerowano stan: {$okZero}".($draft ? ", ustawiono draft: {$okDraft}" : '').", błędy: {$fail}");

            return self::SUCCESS;
        } finally {
            @unlink($path);
        }
    }
}
