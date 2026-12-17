<?php

namespace App\Console\Commands;

use App\Services\DropXl\DropXlOfferSync;
use Illuminate\Console\Command;
use Throwable;

class DropXlOffer extends Command
{
    protected $signature = 'dropxl:offer {--file= : Lokalny plik offer.csv zamiast pobierania} {--zlecone : Tylko jeśli zlecono z panelu}';

    protected $description = 'Aktualizuje stany i ceny produktów DropXL w Shopify (plik stanów i cen, co godzinę)';

    public function handle(DropXlOfferSync $sync): int
    {
        @set_time_limit(0);
        if ($this->option('zlecone')) {
            if (! \Illuminate\Support\Facades\Cache::pull(DropXlOfferSync::REQUEST_KEY)) {
                $this->line('Brak zlecenia.');

                return self::SUCCESS;
            }
        }
        try {
            $file = $this->option('file');
            $st = $file ? $sync->runFile($file, fn ($m) => $this->line($m)) : $sync->run(fn ($m) => $this->line($m));
            $this->info('Gotowe.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
