<?php

namespace App\Console\Commands;

use App\Services\DropXl\DropXlImportService;
use Illuminate\Console\Command;
use Throwable;

class DropXlImport extends Command
{
    protected $signature = 'dropxl:import {--limit=10 : Ile produktów wysłać} {--aktywuj : Aktywuj i opublikuj produkty utworzone wcześniej jako szkice} {--kolejka : Przerób zlecony import (z panelu) do końca}';

    protected $description = 'Wysyła kolejne produkty DropXL do Shopify (aktywne w kanałach jak Songmics albo szkice — wg ustawienia)';

    public function handle(DropXlImportService $import): int
    {
        @set_time_limit(0);
        $limit = max(1, min(500, (int) $this->option('limit')));
        try {
            if ($this->option('kolejka')) {
                $st = $import->work(fn (string $m) => $this->line($m));
                $this->info($st === null ? 'Brak zlecenia albo import już trwa w innym procesie.'
                    : "Stan: {$st['state']}, zrobione {$st['done']}/{$st['limit']}, dodano {$st['created']}, pominięto {$st['skipped']}, błędy {$st['failed']}.");

                return self::SUCCESS;
            }
            if ($this->option('aktywuj')) {
                $st = $import->activateCreated(fn (string $m) => $this->line($m));
                $this->info("Gotowe: aktywowano {$st['created']}, błędy {$st['failed']}.");

                return self::SUCCESS;
            }
            $st = $import->importBatch($limit, fn (string $m) => $this->line($m));
            $this->info("Gotowe: utworzono {$st['created']}, pominięto {$st['skipped']}, błędy {$st['failed']}.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
