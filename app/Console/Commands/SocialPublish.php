<?php

namespace App\Console\Commands;

use App\Models\SocialSetting;
use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;

class SocialPublish extends Command
{
    protected $signature = 'social:publish';

    protected $description = 'Agent postów: publikuje zatwierdzone posty, których godzina nadeszła (Facebook + Instagram).';

    public function handle(SocialPublisher $publisher): int
    {
        @set_time_limit(0);
        $s = SocialSetting::current();
        if (! $s->publish_enabled || ! SocialPublisher::canPublish($s)) {
            $this->line('Publikacja wyłączona albo brak połączenia z Meta.');

            return self::SUCCESS;
        }
        $failed = 0;
        foreach ($publisher->due() as $post) {
            $post = $publisher->publish($post);
            $this->line("#{$post->id} {$post->title}: {$post->status}".($post->error_message ? ' — '.$post->error_message : ''));
            $failed += $post->status === 'failed' ? 1 : 0;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
