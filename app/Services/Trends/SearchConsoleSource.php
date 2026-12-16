<?php

namespace App\Services\Trends;

use App\Models\GoogleConnection;
use App\Services\Google\GoogleAuth;
use Throwable;

/**
 * Google Search Console — czego ludzie szukają w Google, zanim trafią na nelhome.pl.
 * Ostatnie 28 dni vs 28 dni wcześniej (dane Google mają ok. 3 dni opóźnienia). Tylko odczyt.
 */
class SearchConsoleSource
{
    public function __construct(private readonly GoogleAuth $auth) {}

    /**
     * @return array{ok: bool, message: string, items: array<int, array{query: string, clicks: int, impressions: int, impressions_before: int, position: float}>}
     */
    public function fetch(): array
    {
        $c = GoogleConnection::current();
        if (! $c->isConnected() || ! $c->search_console_site) {
            return ['ok' => false, 'message' => 'Nie połączono (Trendy → Połączenie z Google).', 'items' => []];
        }

        try {
            $end = now()->subDays(3);
            $recent = $this->queries($c, $end->copy()->subDays(27)->toDateString(), $end->toDateString());
            $before = $this->queries($c, $end->copy()->subDays(55)->toDateString(), $end->copy()->subDays(28)->toDateString());
        } catch (Throwable $e) {
            $c->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 250), 'items' => []];
        }

        $items = [];
        foreach ($recent as $q => $row) {
            $items[] = $row + ['impressions_before' => $before[$q]['impressions'] ?? 0];
        }
        usort($items, fn ($a, $b) => $b['impressions'] <=> $a['impressions']);

        return ['ok' => true, 'message' => 'Zapytań z Google do sklepu: '.count($items).' (28 dni).', 'items' => array_slice($items, 0, 60)];
    }

    /** @return array<string, array{query: string, clicks: int, impressions: int, position: float}> */
    private function queries(GoogleConnection $c, string $from, string $to): array
    {
        $site = rawurlencode((string) $c->search_console_site);
        $res = $this->auth->http($c)->post("https://www.googleapis.com/webmasters/v3/sites/{$site}/searchAnalytics/query", [
            'startDate' => $from, 'endDate' => $to, 'dimensions' => ['query'], 'rowLimit' => 250,
        ]);
        if ($res->failed()) {
            throw new \RuntimeException('Search Console: '.GoogleAuth::error($res));
        }

        $out = [];
        foreach ($res->json('rows', []) as $r) {
            $q = TrendAnalyst::clean((string) ($r['keys'][0] ?? ''));
            if ($q === '') {
                continue;
            }
            $out[$q] = ['query' => $q, 'clicks' => (int) ($r['clicks'] ?? 0), 'impressions' => (int) ($r['impressions'] ?? 0),
                'position' => round((float) ($r['position'] ?? 0), 1)];
        }

        return $out;
    }
}
