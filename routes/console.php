<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use App\Models\SyncSetting;
use Illuminate\Support\Facades\Schedule;

// Automat: co minutę sprawdzamy, czy nadeszła ustawiona godzina synchronizacji.
// withoutOverlapping chroni przed równoległymi przebiegami.
Schedule::command('songmics:sync')
    ->everyMinute()
    ->withoutOverlapping(120)
    ->when(function (): bool {
        try {
            $s = SyncSetting::current();
        } catch (\Throwable) {
            return false; // np. przed migracjami
        }
        if (! $s->schedule_enabled) {
            return false;
        }
        $now = now()->format('H:i');

        return $now === $s->schedule_time_1 || ($s->schedule_time_2 && $now === $s->schedule_time_2);
    });

// Songmics: „Uruchom teraz” / wgrany plik z panelu — wykonuje serwer (żądanie przeglądarki ma limit czasu).
Schedule::command('songmics:sync --zlecone')
    ->everyMinute()
    ->name('songmics-sync-zlecone')
    ->withoutOverlapping(180)
    ->runInBackground()
    ->when(fn (): bool => \Illuminate\Support\Facades\Cache::has(\App\Services\SongmicsQueue::REQUEST_KEY));

// DropXL: codzienne odświeżenie katalogu (tylko lokalna baza, bez zmian w Shopify).
Schedule::command('dropxl:catalog')
    ->dailyAt((string) config('neltools.dropxl.catalog_time', '04:30'))
    ->withoutOverlapping(180)
    ->runInBackground()
    ->when(fn (): bool => app(\App\Services\DropXl\DropXlCatalogService::class)->isConfigured());

// DropXL: synchronizacja zlecona przyciskiem w panelu — sprawdzane co minutę.
Schedule::command('dropxl:catalog --queued')
    ->everyMinute()
    ->withoutOverlapping(180)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Models\DropxlCatalogRun::where('status', 'queued')->exists();
        } catch (\Throwable) {
            return false;
        }
    });

// Znak życia harmonogramu — panel DropXL ostrzega, gdy cron `schedule:run` nie działa na serwerze.
Schedule::call(function (): void {
    \Illuminate\Support\Facades\Cache::forever(\App\Services\DropXl\DropXlCatalogService::SCHEDULER_KEY, now()->timestamp);
})->everyMinute()->name('neltools-heartbeat');

// DropXL: stany i ceny produktów już wysłanych do Shopify — co N godzin (ustawienie w panelu, domyślnie 3).
Schedule::command('dropxl:offer')
    ->hourlyAt(20)
    ->withoutOverlapping(55)
    ->runInBackground()
    ->when(function (): bool {
        try {
            $every = max(1, (int) (\App\Models\DropxlSetting::current()->offer_every_hours ?: 3));

            return now()->hour % $every === 0
                && app(\App\Services\DropXl\DropXlOfferSync::class)->isConfigured()
                && \App\Models\DropxlImport::where('status', 'created')->exists();
        } catch (\Throwable) {
            return false;
        }
    });

// DropXL: „Przelicz ceny / Aktualizuj stany teraz” z panelu — wykonuje serwer (nie żądanie przeglądarki, które ma limit czasu).
Schedule::command('dropxl:offer --zlecone')
    ->everyMinute()
    ->name('dropxl-offer-zlecone')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(fn (): bool => \Illuminate\Support\Facades\Cache::has(\App\Services\DropXl\DropXlOfferSync::REQUEST_KEY));

// Agent trendów: raport o godzinach z ustawień (czas polski) albo zlecony przyciskiem "Odśwież teraz".
Schedule::command('trends:report')
    ->everyMinute()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Services\Trends\TrendReportService::isDue(\App\Models\TrendSetting::current());
        } catch (\Throwable) {
            return false;
        }
    });

Schedule::command('trends:report --queued')
    ->everyMinute()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Models\TrendReport::where('status', 'queued')->exists();
        } catch (\Throwable) {
            return false;
        }
    });

// Zlecony import DropXL: jeśli proces w tle padł albo nie wystartował — wznów (co minutę, nigdy dwa naraz).
Schedule::command('dropxl:import --kolejka')
    ->everyMinute()
    ->name('dropxl-import-kolejka')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->when(function (): bool {
        try {
            $svc = app(\App\Services\DropXl\DropXlImportService::class);

            return $svc->pendingLeft() > 0 && ! $svc->workerAlive();
        } catch (\Throwable) {
            return false;
        }
    });

// Agent postów FB/IG: codzienne przygotowanie postów (godzina z ustawień, czas polski) albo zlecone przyciskiem.
Schedule::command('social:prepare')
    ->everyMinute()
    ->name('social-prepare')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Services\Social\SocialPostService::isPrepareDue(\App\Models\SocialSetting::current());
        } catch (\Throwable) {
            return false;
        }
    });

Schedule::command('social:prepare --queued')
    ->everyMinute()
    ->name('social-prepare-queued')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Models\SocialSetting::current()->prepare_requested_at !== null;
        } catch (\Throwable) {
            return false;
        }
    });

// Agent postów FB/IG: e-mail, gdy godzina posta się zbliża, a nadal nie jest zatwierdzony.
Schedule::command('social:remind')
    ->everyMinute()
    ->name('social-remind')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(function (): bool {
        try {
            $s = \App\Models\SocialSetting::current();

            return \App\Services\Social\SocialReminder::active($s)
                && app(\App\Services\Social\SocialReminder::class)->dueSoon($s)->isNotEmpty();
        } catch (\Throwable) {
            return false;
        }
    });

// Agent postów FB/IG: publikacja zatwierdzonych postów o ich godzinie (gdy włączona w panelu).
Schedule::command('social:publish')
    ->everyMinute()
    ->name('social-publish')
    ->withoutOverlapping(15)
    ->runInBackground()
    ->when(function (): bool {
        try {
            $s = \App\Models\SocialSetting::current();
            if (! $s->publish_enabled) {
                return false;
            }
            if (! \App\Services\Social\SocialPublisher::canPublish($s)) {
                \Illuminate\Support\Facades\Cache::forever(\App\Console\Commands\SocialPublish::LAST_KEY, ['at' => now()->timestamp, 'msg' => 'Brak pełnego połączenia z Meta (token/strona/adres obrazków).']);

                return false;
            }
            $due = app(\App\Services\Social\SocialPublisher::class)->due()->isNotEmpty();
            if (! $due) {
                \Illuminate\Support\Facades\Cache::forever(\App\Console\Commands\SocialPublish::LAST_KEY, ['at' => now()->timestamp, 'msg' => 'Brak postów do publikacji w tej chwili.']);
            }

            return $due;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Cache::forever(\App\Console\Commands\SocialPublish::LAST_KEY, ['at' => now()->timestamp, 'msg' => 'Błąd sprawdzania: '.mb_substr($e->getMessage(), 0, 500)]);

            return false;
        }
    });

// Allegro: zlecenia z panelu od razu, a gdy automat jest włączony — zamówienia, stany i ceny co 15 minut.
Schedule::command('allegro:sync')
    ->everyMinute()
    ->name('allegro-sync')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->when(function (): bool {
        try {
            return \App\Services\Allegro\AllegroRunner::hasWork();
        } catch (\Throwable) {
            return false;
        }
    });

// Agent SEO: codzienny audyt i propozycje (od godziny z ustawień, czas polski) albo zlecenie z panelu.
Schedule::command('seo:run')
    ->everyMinute()
    ->name('seo-run')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->when(function (): bool {
        try {
            $s = \App\Models\SeoSetting::current();

            return $s->requested_at !== null || \App\Services\Seo\SeoAgent::isDue($s);
        } catch (\Throwable) {
            return false;
        }
    });
