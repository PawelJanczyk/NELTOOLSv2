<?php

namespace App\Console\Commands;

use App\Models\SeoSetting;
use App\Services\Seo\SeoAgent;
use Illuminate\Console\Command;

class SeoRun extends Command
{
    protected $signature = 'seo:run';

    protected $description = 'Agent SEO: audyt sklepu i propozycje poprawek do zatwierdzenia. Bez zmian w sklepie.';

    public function handle(SeoAgent $agent): int
    {
        @set_time_limit(0);
        $manual = SeoSetting::current()->requested_at !== null;
        $errors = $agent->run($manual, fn (string $m) => $this->line($m));
        foreach ($errors as $e) {
            $this->warn($e);
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
