<?php

namespace App\Services\Trends;

use App\Models\TrendKeyword;
use App\Models\TrendSetting;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Google Trends (Polska, ostatnie 3 miesiące) dla listy fraz z branży.
 *
 * Oficjalne API Google Trends jest w wersji testowej (alfa, zapisy na listę). Do czasu przyznania
 * dostępu korzystamy z tych samych danych, które pokazuje strona trends.google.com — w małej ilości:
 * kilkadziesiąt fraz na raport (rotacja), paczki po 5, z przerwami. Na błąd 429 (za dużo zapytań)
 * natychmiast przerywamy i zapisujemy, co udało się pobrać. Źródło można wyłączyć w panelu.
 */
class GoogleTrendsSource
{
    private const BASE = 'https://trends.google.com/trends/api';

    private CookieJar $jar;

    public function __construct()
    {
        $this->jar = new CookieJar;
    }

    /**
     * Odświeża część fraz (rotacyjnie) i zwraca stan źródła.
     *
     * @return array{ok: bool, checked: int, message: string}
     */
    public function refresh(TrendSetting $s, ?callable $log = null): array
    {
        $all = $s->keywordList();
        if ($all === []) {
            return ['ok' => false, 'checked' => 0, 'message' => 'Brak fraz do sprawdzenia.'];
        }

        $per = max(5, min(100, (int) $s->trends_per_run));
        $offset = (int) $s->trends_offset % count($all);
        $slice = array_slice(array_merge(array_slice($all, $offset), array_slice($all, 0, $offset)), 0, min($per, count($all)));

        $checked = 0;
        $error = null;
        try {
            $this->warmUp();
            foreach (array_chunk($slice, 5) as $i => $batch) {
                if ($i > 0) {
                    usleep((int) (config('neltools.trends.pause_ms', 1500) * 1000));
                }
                $series = $this->interestOverTime($batch);
                foreach ($series as $keyword => $values) {
                    $stats = self::growth($values);
                    TrendKeyword::updateOrCreate(['keyword' => $keyword], $stats + ['checked_at' => now()]);
                    $checked++;
                }
                $log && $log('Google Trends: '.implode(', ', $batch));
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $s->update(['trends_offset' => ($offset + $checked) % max(1, count($all))]);

        if ($error !== null) {
            return ['ok' => $checked > 0, 'checked' => $checked,
                'message' => ($checked > 0 ? "Sprawdzono {$checked} fraz, potem błąd: " : 'Błąd: ').mb_substr($error, 0, 200)];
        }

        return ['ok' => true, 'checked' => $checked, 'message' => "Sprawdzono {$checked} z ".count($all).' fraz (reszta w kolejnych raportach).'];
    }

    /**
     * Wzrost: średnia z ostatnich 14 dni vs średnia z wcześniejszego okresu.
     *
     * @param  array<int, int|float>  $values
     * @return array{growth_percent: ?float, recent_avg: ?float}
     */
    public static function growth(array $values): array
    {
        $n = count($values);
        if ($n < 21) {
            return ['growth_percent' => null, 'recent_avg' => null];
        }
        $recent = array_slice($values, -14);
        $before = array_slice($values, 0, $n - 14);
        $r = array_sum($recent) / count($recent);
        $b = array_sum($before) / count($before);
        if ($b < 1 && $r < 1) {
            return ['growth_percent' => null, 'recent_avg' => round($r, 1)];
        }

        return ['growth_percent' => round(($r - max($b, 1)) / max($b, 1) * 100, 1), 'recent_avg' => round($r, 1)];
    }

    private function warmUp(): void
    {
        // Strona główna ustawia ciasteczko, bez którego API często odpowiada 429.
        $this->http()->get('https://trends.google.com/trends/?geo=PL');
    }

    /**
     * @param  array<int, string>  $keywords  maks. 5
     * @return array<string, array<int, int>>
     */
    private function interestOverTime(array $keywords): array
    {
        $req = [
            'comparisonItem' => array_map(fn ($k) => ['keyword' => $k, 'geo' => 'PL', 'time' => 'today 3-m'], $keywords),
            'category' => 0,
            'property' => '',
        ];
        $explore = $this->get(self::BASE.'/explore', ['hl' => 'pl', 'tz' => '-60', 'req' => json_encode($req, JSON_UNESCAPED_UNICODE)]);

        $widget = null;
        foreach ($explore['widgets'] ?? [] as $w) {
            if (($w['id'] ?? '') === 'TIMESERIES') {
                $widget = $w;
                break;
            }
        }
        if ($widget === null) {
            throw new RuntimeException('Google Trends: brak danych w odpowiedzi.');
        }

        $data = $this->get(self::BASE.'/widgetdata/multiline', [
            'hl' => 'pl', 'tz' => '-60',
            'req' => json_encode($widget['request'], JSON_UNESCAPED_UNICODE),
            'token' => $widget['token'],
        ]);

        $out = array_fill_keys($keywords, []);
        foreach ($data['default']['timelineData'] ?? [] as $point) {
            foreach ($keywords as $i => $k) {
                $out[$k][] = (int) ($point['value'][$i] ?? 0);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function get(string $url, array $query): array
    {
        $res = $this->http()->get($url, $query);
        if ($res->status() === 429) {
            throw new RuntimeException('Google Trends ogranicza liczbę zapytań (429) — reszta fraz w następnym raporcie.');
        }
        if ($res->failed()) {
            throw new RuntimeException('Google Trends HTTP '.$res->status());
        }

        return self::decode($res->body());
    }

    /** Odpowiedzi Google Trends zaczynają się od zabezpieczenia ")]}'" — trzeba je obciąć. */
    public static function decode(string $body): array
    {
        $pos = strpos($body, '{');
        $json = $pos === false ? null : json_decode(substr($body, $pos), true);
        if (! is_array($json)) {
            throw new RuntimeException('Google Trends: nieczytelna odpowiedź.');
        }

        return $json;
    }

    private function http()
    {
        return Http::withOptions(['cookies' => $this->jar])
            ->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
                'Accept-Language' => 'pl-PL,pl;q=0.9',
            ])
            ->timeout(30);
    }
}
