<?php

namespace App\Console\Commands;

use App\Services\DropXl\DropXlCatalogService;
use Illuminate\Console\Command;
use Throwable;

class DropXlCatalog extends Command
{
    protected $signature = 'dropxl:catalog {--file= : Lokalny plik (CSV lub ZIP) zamiast pobierania z feed.vidaxl.io} {--queued : Wykonaj tylko zlecenie z panelu (przycisk Synchronizuj), jeśli czeka}';

    protected $description = 'Pobiera katalog DropXL, odświeża drzewo kategorii i zapisuje produkty z wybranych kategorii (bez zmian w Shopify)';

    public function handle(DropXlCatalogService $service): int
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $log = fn (string $m) => $this->line($m);

        try {
            if ($this->option('queued')) {
                $run = $service->runQueued($log);
                if ($run === null) {
                    return self::SUCCESS; // nic nie czeka
                }
                $this->info("Przebieg #{$run->id}: {$run->status}.");

                return self::SUCCESS;
            }

            $service->failStaleRuns();
            if ($service->isRunning()) {
                $this->warn('Inna synchronizacja DropXL właśnie trwa — pomijam.');

                return self::SUCCESS;
            }

            $file = $this->option('file');
            $run = $file
                ? $service->processFile($file, basename($file), $log)
                : $service->refreshFromFeed($log);
            $this->info("Przebieg #{$run->id}: {$run->status}.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
