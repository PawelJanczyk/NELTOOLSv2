<?php

namespace App\Console\Commands;

use App\Models\SocialSetting;
use App\Services\Social\SocialPostService;
use App\Services\Social\SocialReminder;
use Illuminate\Console\Command;

class SocialPrepare extends Command
{
    protected $signature = 'social:prepare {--queued : Wykonaj tylko, jeśli zlecono przyciskiem w panelu}';

    protected $description = 'Agent postów: przygotuj posty na dziś (produkt + treść + grafika). Bez publikacji.';

    public function handle(SocialPostService $service, SocialReminder $reminder): int
    {
        @set_time_limit(0);
        $s = SocialSetting::current();
        $manual = $s->prepare_requested_at !== null;
        if ($this->option('queued') && ! $manual) {
            $this->line('Brak zleceń.');

            return self::SUCCESS;
        }

        // Z przycisku: jeśli dzisiejsze godziny już minęły, i tak przygotuj podgląd.
        $res = $service->prepareDay(includePast: $manual, log: fn (string $m) => $this->line($m));
        $this->info("Przygotowano postów: {$res['created']}.");
        foreach ($res['errors'] as $e) {
            $this->warn($e);
        }
        if (! $manual) {
            $this->line('Przypomnienie e-mail: '.$reminder->morning().' post(ów).');
        }

        return $res['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
