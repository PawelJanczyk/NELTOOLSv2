<?php

namespace App\Console\Commands;

use App\Services\Allegro\AllegroRunner;
use Illuminate\Console\Command;

class AllegroSync extends Command
{
    protected $signature = 'allegro:sync {--teraz : Pełny przebieg bez czekania na swoją kolej}';

    protected $description = 'Allegro: wystawia zlecone oferty, przenosi zamówienia do Shopify, aktualizuje stany i ceny.';

    public function handle(AllegroRunner $runner): int
    {
        @set_time_limit(0);
        $this->line($runner->run((bool) $this->option('teraz')));

        return self::SUCCESS;
    }
}
