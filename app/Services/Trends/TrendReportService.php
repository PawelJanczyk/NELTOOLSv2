<?php

namespace App\Services\Trends;

use App\Mail\TrendReportMail;
use App\Models\TrendKeyword;
use App\Models\TrendReport;
use App\Models\TrendSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Raport trendów: zbiera sygnały → AI układa tematy → dopasowanie do katalogu DropXL → zapis + e-mail.
 * Niczego nie zmienia w Shopify ani w wyborze produktów.
 */
class TrendReportService
{
    public const TZ = 'Europe/Warsaw';

    public function __construct(
        private readonly GoogleTrendsSource $trends,
        private readonly ShopifySalesSource $sales,
        private readonly TrendAnalyst $analyst,
        private readonly TrendCatalogMatcher $matcher,
    ) {}

    /** Czy teraz (czas polski) jest godzina raportu z ustawień. */
    public static function isDue(TrendSetting $s, ?\DateTimeInterface $now = null): bool
    {
        $now = $now ? Carbon::instance($now) : now();

        return $s->enabled && in_array($now->copy()->setTimezone(self::TZ)->format('H:i'), $s->times(), true);
    }

    public function run(?TrendReport $report = null, bool $sendMail = true, ?callable $log = null): TrendReport
    {
        $log ??= fn (string $m) => null;
        $s = TrendSetting::current();
        $report ??= TrendReport::create(['trigger' => 'schedule']);
        $report->update(['status' => 'running', 'started_at' => now(), 'error_message' => null]);
        $sources = [];

        try {
            // 1. Google Trends
            if ($s->google_trends_enabled) {
                $log('Google Trends…');
                $sources['google_trends'] = $this->trends->refresh($s, $log);
            } else {
                $sources['google_trends'] = ['ok' => false, 'checked' => 0, 'message' => 'Wyłączone w ustawieniach.'];
            }
            $trendRows = TrendKeyword::whereNotNull('growth_percent')
                ->where('checked_at', '>=', now()->subDays(10))
                ->orderByDesc('growth_percent')->limit(60)
                ->get(['keyword', 'growth_percent', 'recent_avg'])
                ->map(fn ($k) => ['keyword' => $k->keyword, 'growth_percent' => $k->growth_percent, 'recent_avg' => $k->recent_avg])
                ->all();

            // 2. Sprzedaż nelhome.pl
            $log('Sprzedaż nelhome.pl…');
            $sales = $this->sales->fetch();
            $sources['sales'] = ['ok' => $sales['ok'], 'message' => $sales['message']];

            // 3. AI
            $log('Analiza AI…');
            $categories = $this->matcher->categoryOutline();
            $result = $this->analyst->analyse($trendRows, $sales['items'], $categories,
                now()->setTimezone(self::TZ)->locale('pl')->isoFormat('dddd, D MMMM YYYY'));
            $sources['ai'] = ['ok' => true, 'message' => 'Tematów: '.count($result['topics']).'.'];

            // 4. Dopasowanie do katalogu
            $log('Dopasowanie do katalogu DropXL…');
            foreach ($result['topics'] as $i => $t) {
                $m = $this->matcher->match($t['search_terms'], $t['categories']);
                $report->topics()->create(array_merge($t, [
                    'position' => $i,
                    'categories' => $m['categories'],
                    'products' => $m['products'],
                ]));
            }

            $report->update([
                'status' => 'completed',
                'summary' => $result['summary'],
                'sources' => $sources,
                'sales' => array_slice($sales['items'], 0, 10),
                'cost_pln' => $result['cost_pln'],
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            $report->update(['status' => 'failed', 'sources' => $sources, 'finished_at' => now(),
                'error_message' => mb_substr($e->getMessage(), 0, 1000)]);
            $log('Błąd: '.$e->getMessage());

            return $report->refresh();
        }

        if ($sendMail && $s->email) {
            $this->mail($report->refresh(), (string) $s->email);
        }

        return $report->refresh();
    }

    public function mail(TrendReport $report, string $to): bool
    {
        try {
            Mail::to($to)->send(new TrendReportMail($report->load('topics')));
            $report->update(['emailed_at' => now(), 'email_error' => null]);

            return true;
        } catch (Throwable $e) {
            $report->update(['email_error' => mb_substr($e->getMessage(), 0, 500)]);

            return false;
        }
    }

    /** Czy serwer ma skonfigurowaną prawdziwą wysyłkę (a nie tylko zapis do logu). */
    public static function mailConfigured(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array', ''], true);
    }
}
