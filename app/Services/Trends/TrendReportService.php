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
        private readonly MerchantBestSellersSource $merchant,
        private readonly SearchConsoleSource $searchConsole,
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

            // 3. Google Merchant Center (bestsellery w Polsce) i Search Console
            $log('Google Merchant Center…');
            $best = $this->merchant->fetch();
            $sources['merchant'] = ['ok' => $best['ok'], 'message' => $best['message']];
            $log('Google Search Console…');
            $queries = $this->searchConsole->fetch();
            $sources['search_console'] = ['ok' => $queries['ok'], 'message' => $queries['message']];

            // 4. AI
            $log('Analiza AI…');
            $categories = $this->matcher->categoryOutline();
            $result = $this->analyst->analyse($trendRows, $sales['items'], $categories,
                now()->setTimezone(self::TZ)->locale('pl')->isoFormat('dddd, D MMMM YYYY'),
                self::bestForAi($best['items']), $queries['items']);
            $sources['ai'] = ['ok' => true, 'message' => 'Tematów: '.count($result['topics']).'.'];

            // 5. Dopasowanie do katalogu
            $log('Dopasowanie do katalogu DropXL…');
            $position = 0;
            $direct = $this->matcher->byEans(array_merge(...array_map(fn ($b) => $b['gtins'] ?? [], $best['items'] ?: [[]])));
            if ($direct !== []) {
                // Te same produkty (ten sam kod EAN) są w Google wśród bestsellerów w Polsce — najmocniejszy sygnał.
                $report->topics()->create([
                    'position' => $position++,
                    'name' => 'Bestsellery Google Zakupy dostępne u dostawcy',
                    'direction' => 'rosnie',
                    'basis' => 'dane',
                    'why' => 'Te produkty (ten sam kod EAN) są w tym tygodniu wśród najczęściej kupowanych w Google w Polsce.',
                    'search_terms' => [],
                    'categories' => [],
                    'products' => $direct,
                ]);
            }
            foreach ($result['topics'] as $t) {
                $m = $this->matcher->match($t['search_terms'], $t['categories']);
                $report->topics()->create(array_merge($t, [
                    'position' => $position++,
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

    /** Skrócona lista bestsellerów dla AI (bez kodów EAN, które tylko zajmują miejsce). */
    public static function bestForAi(array $items): array
    {
        return array_map(fn ($b) => [
            'pozycja' => $b['rank'], 'poprzednio' => $b['previous_rank'], 'nazwa' => $b['title'],
            'kategoria' => $b['category'], 'popyt' => $b['demand'], 'zmiana_popytu' => $b['demand_change'],
        ], array_slice($items, 0, 80));
    }

    public function mail(TrendReport $report, string $to): bool
    {
        if (! self::mailConfigured()) {
            // Bez prawdziwej wysyłki Laravel tylko zapisuje mail do logu — nie udajemy, że wyszedł.
            $report->update(['emailed_at' => null]);

            return false;
        }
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
        return \App\Services\Mail\PanelMailer::configured();
    }
}
