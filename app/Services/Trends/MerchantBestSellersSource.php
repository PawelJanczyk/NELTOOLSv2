<?php

namespace App\Services\Trends;

use App\Models\GoogleConnection;
use App\Services\Google\GoogleAuth;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Google Merchant Center — „Popularne produkty” (bestsellery w Google w Polsce, tygodniowo).
 * Oficjalne API, tylko odczyt. Kategorie Google: 436 Meble, 536 Dom i ogród.
 */
class MerchantBestSellersSource
{
    public const CATEGORIES = [436 => 'Meble', 536 => 'Dom i ogród'];

    public function __construct(private readonly GoogleAuth $auth) {}

    /**
     * @return array{ok: bool, message: string, items: array<int, array<string, mixed>>}
     */
    public function fetch(): array
    {
        $c = GoogleConnection::current();
        if (! $c->isConnected() || ! $c->merchant_account_id) {
            return ['ok' => false, 'message' => 'Nie połączono (Trendy → Połączenie z Google).', 'items' => []];
        }

        try {
            $items = [];
            // Ostatni pełny tydzień (raport tygodniowy liczony od poniedziałku); jeśli pusty — tydzień wcześniej.
            $monday = Carbon::now('Europe/Warsaw')->startOfWeek()->subWeek();
            foreach ([0, 1] as $back) {
                $date = $monday->copy()->subWeeks($back)->toDateString();
                foreach (self::CATEGORIES as $id => $name) {
                    foreach ($this->query($c, $date, $id) as $row) {
                        $items[] = $row + ['category_group' => $name];
                    }
                }
                if ($items !== []) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $c->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 250), 'items' => []];
        }

        if ($items === []) {
            return ['ok' => false, 'message' => 'Google nie udostępnił danych o bestsellerach dla tego konta (konto może jeszcze nie spełniać warunków raportu „Popularne produkty”).', 'items' => []];
        }

        return ['ok' => true, 'message' => 'Bestsellery Google w Polsce: '.count($items).' pozycji (tydzień od '.$items[0]['report_date'].').', 'items' => $items];
    }

    /** @return array<int, array<string, mixed>> */
    private function query(GoogleConnection $c, string $date, int $categoryId): array
    {
        $sql = 'SELECT report_date, report_granularity, report_country_code, report_category_id, rank, previous_rank, '
            .'title, category_l1, category_l2, category_l3, variant_gtins, relative_demand, relative_demand_change, inventory_status '
            .'FROM best_sellers_product_cluster_view '
            ."WHERE report_date = '{$date}' AND report_granularity = 'WEEKLY' AND report_country_code = 'PL' "
            ."AND report_category_id = {$categoryId}";

        $res = $this->auth->http($c)->post(
            "https://merchantapi.googleapis.com/reports/v1/accounts/{$c->merchant_account_id}/reports:search",
            ['query' => $sql, 'pageSize' => 100]
        );
        if ($res->failed()) {
            throw new \RuntimeException('Merchant Center: '.GoogleAuth::error($res));
        }

        $out = [];
        foreach ($res->json('results', []) as $r) {
            $v = $r['bestSellersProductClusterView'] ?? null;
            if (! is_array($v)) {
                continue;
            }
            $out[] = [
                'report_date' => $date,
                'rank' => (int) ($v['rank'] ?? 0),
                'previous_rank' => isset($v['previousRank']) ? (int) $v['previousRank'] : null,
                'title' => TrendAnalyst::clean((string) ($v['title'] ?? '')),
                'category' => trim(implode(' > ', array_filter([$v['categoryL1'] ?? null, $v['categoryL2'] ?? null, $v['categoryL3'] ?? null]))),
                'demand' => (string) ($v['relativeDemand'] ?? ''),
                'demand_change' => (string) ($v['relativeDemandChange'] ?? ''),
                'gtins' => array_values(array_slice((array) ($v['variantGtins'] ?? []), 0, 10)),
            ];
        }
        usort($out, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return array_slice($out, 0, 60);
    }
}
