<?php

namespace App\Console\Commands;

use App\Services\DropXl\DropXlImportService;
use Illuminate\Console\Command;
use Throwable;

class DropXlImport extends Command
{
    protected $signature = 'dropxl:import {--limit=10 : Ile produktów wysłać (jako szkice)}';

    protected $description = 'Wysyła kolejne produkty DropXL do Shopify jako SZKICE, bez publikacji w kanałach sprzedaży';

    public function handle(DropXlImportService $import): int
    {
        @set_time_limit(0);
        $limit = max(1, min(500, (int) $this->option('limit')));
        try {
            $st = $import->importBatch($limit, fn (string $m) => $this->line($m));
            $this->info("Gotowe: utworzono {$st['created']}, pominięto {$st['skipped']}, błędy {$st['failed']}.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
