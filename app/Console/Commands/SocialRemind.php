<?php

namespace App\Console\Commands;

use App\Services\Social\SocialReminder;
use Illuminate\Console\Command;

class SocialRemind extends Command
{
    protected $signature = 'social:remind';

    protected $description = 'Agent postów: e-mail z przypomnieniem o postach, których godzina się zbliża, a nie są zatwierdzone.';

    public function handle(SocialReminder $reminder): int
    {
        $this->line('Wysłano przypomnień o postach: '.$reminder->soon().'.');

        return self::SUCCESS;
    }
}
