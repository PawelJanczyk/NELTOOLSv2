<?php

namespace App\Services\Trends;

use App\Services\ShopifyClient;
use Throwable;

/**
 * Sprzedaż w nelhome.pl: ostatnie 14 dni vs 14 dni wcześniej (tylko odczyt zamówień).
 */
class ShopifySalesSource
{
    public function __construct(private readonly ShopifyClient $shopify) {}

    /**
     * @return array{ok: bool, message: string, items: array<int, array{title: string, type: string, recent: int, before: int}>}
     */
    public function fetch(): array
    {
        if (! $this->shopify->isConfigured()) {
            return ['ok' => false, 'message' => 'Shopify nie jest skonfigurowane.', 'items' => []];
        }

        $since = now()->subDays(28)->toIso8601String();
        $split = now()->subDays(14);
        $agg = [];
        $orders = 0;
        $cursor = null;

        try {
            for ($page = 0; $page < 10; $page++) {
                $data = $this->shopify->graphql(<<<'GQL'
                    query($q: String!, $after: String) {
                      orders(first: 100, query: $q, after: $after, sortKey: CREATED_AT) {
                        pageInfo { hasNextPage endCursor }
                        nodes {
                          createdAt
                          lineItems(first: 50) { nodes { title quantity product { productType } } }
                        }
                      }
                    }
                    GQL, ['q' => "created_at:>={$since} -status:cancelled", 'after' => $cursor]);

                $conn = $data['orders'] ?? $data['data']['orders'] ?? null;
                if ($conn === null) {
                    break;
                }
                foreach ($conn['nodes'] ?? [] as $o) {
                    $orders++;
                    $recent = strtotime((string) $o['createdAt']) >= $split->timestamp;
                    foreach ($o['lineItems']['nodes'] ?? [] as $li) {
                        $title = trim((string) $li['title']);
                        if ($title === '') {
                            continue;
                        }
                        $row = &$agg[$title];
                        $row ??= ['title' => $title, 'type' => (string) ($li['product']['productType'] ?? ''), 'recent' => 0, 'before' => 0];
                        $row[$recent ? 'recent' : 'before'] += (int) $li['quantity'];
                        unset($row);
                    }
                }
                if (! ($conn['pageInfo']['hasNextPage'] ?? false)) {
                    break;
                }
                $cursor = $conn['pageInfo']['endCursor'];
            }
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'read_orders') || str_contains($msg, 'ACCESS_DENIED') || str_contains($msg, 'access')) {
                $msg = 'Aplikacja w Shopify nie ma uprawnienia do odczytu zamówień (read_orders).';
            }

            return ['ok' => false, 'message' => mb_substr($msg, 0, 250), 'items' => []];
        }

        $items = array_values($agg);
        usort($items, fn ($a, $b) => [$b['recent'], $b['before']] <=> [$a['recent'], $a['before']]);

        return ['ok' => true, 'message' => "Zamówienia z 28 dni: {$orders}.", 'items' => array_slice($items, 0, 30)];
    }
}
