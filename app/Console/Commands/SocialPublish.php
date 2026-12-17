<?php

namespace App\Console\Commands;

use App\Models\SocialSetting;
use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SocialPublish extends Command
{
    protected $signature = 'social:publish';

    protected $description = 'Agent postów: publikuje zatwierdzone posty, których godzina nadeszła (Facebook + Instagram).';

    public const LAST_KEY = 'neltools:social_publish_last';

    public function handle(SocialPublisher $publisher): int
    {
        @set_time_limit(0);
        try {
            $s = SocialSetting::current();
            if (! $s->publish_enabled || ! SocialPublisher::canPublish($s)) {
                $this->remember('Publikacja wyłączona albo brak połączenia z Meta.');

                return self::SUCCESS;
            }
            $failed = 0;
            $lines = [];
            foreach ($publisher->due() as $post) {
                $post = $publisher->publish($post);
                $lines[] = "{$post->title}: ".($post->status === 'published' ? 'opublikowany' : 'błąd — '.$post->error_message);
                $failed += $post->status === 'failed' ? 1 : 0;
            }
            $this->remember($lines === [] ? 'Brak postów do publikacji w tej chwili.' : implode("\n", $lines));

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->remember('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function remember(string $msg): void
    {
        $this->line($msg);
        Cache::forever(self::LAST_KEY, ['at' => now()->timestamp, 'msg' => mb_substr($msg, 0, 1000)]);
    }
}
