<?php

namespace App\Services\Allegro;

use App\Services\ShopifyClient;
use Illuminate\Support\Facades\Cache;

/** Przeglądanie produktów sklepu (na żywo z Shopify), żeby wybrać je do wystawienia na Allegro. */
class AllegroShopBrowser
{
    public const SORT = ['title' => 'nazwa A–Z', 'newest' => 'najnowsze', 'stock' => 'największy stan'];

    private const PER_PAGE = 30;

    public function __construct(private readonly ShopifyClient $shopify) {}

    /** @return array<string, string> numer kolekcji => nazwa z liczbą produktów */
    public function categories(): array
    {
        return Cache::remember('neltools:allegro_categories', 3600, function () {
            $out = [];
            $cursor = null;
            do {
                $c = $this->shopify->graphql('query($cursor: String) { collections(first: 250, after: $cursor, sortKey: TITLE) { pageInfo { hasNextPage endCursor } nodes { id title productsCount { count } } } }',
                    ['cursor' => $cursor])['collections'] ?? [];
                foreach ($c['nodes'] ?? [] as $n) {
                    if (($count = (int) ($n['productsCount']['count'] ?? 0)) > 0) {
                        $out[(string) preg_replace('/\D/', '', $n['id'])] = trim($n['title'])." ({$count})";
                    }
                }
                $cursor = $c['pageInfo']['endCursor'] ?? null;
            } while ($c['pageInfo']['hasNextPage'] ?? false);

            return $out;
        });
    }

    /**
     * @param array{category?: ?string, q?: ?string, sort?: ?string, in_stock?: bool, after?: ?string, before?: ?string} $f
     * @return array{items: array<int, array>, prev: ?string, next: ?string}
     */
    public function products(array $f, int $reserve): array
    {
        $query = ['status:active'];
        if (! empty($f['category'])) {
            $query[] = 'collection_id:'.preg_replace('/\D/', '', $f['category']);
        }
        if ($f['in_stock'] ?? false) {
            $query[] = 'inventory_total:>'.$reserve;
        }
        // znaki składni wyszukiwarki Shopify zamieniamy na spacje; każde słowo musi wystąpić
        foreach (preg_split('/\s+/u', preg_replace('/[^\p{L}\p{N}\-.,]+/u', ' ', (string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (! in_array(strtoupper($word), ['AND', 'OR', 'NOT'], true) && ($word = ltrim($word, '-')) !== '') {
                $query[] = $word;
            }
        }
        [$sort, $reverse] = match ($f['sort'] ?? 'title') {
            'newest' => ['CREATED_AT', true],
            'stock' => ['INVENTORY_TOTAL', true],
            default => ['TITLE', false],
        };
        $back = ! empty($f['before']);
        $res = $this->shopify->graphql(<<<'GQL'
        query($q: String!, $first: Int, $after: String, $last: Int, $before: String, $sort: ProductSortKeys, $reverse: Boolean) {
          products(first: $first, after: $after, last: $last, before: $before, query: $q, sortKey: $sort, reverse: $reverse) {
            pageInfo { hasNextPage hasPreviousPage startCursor endCursor }
            nodes {
              title
              featuredMedia { preview { image { url } } }
              supplier: metafield(namespace: "nelhome", key: "supplier") { value }
              variants(first: 10) { nodes { sku title price inventoryQuantity } }
            }
          }
        }
        GQL, ['q' => implode(' AND ', $query), 'sort' => $sort, 'reverse' => $reverse]
            + ($back ? ['last' => self::PER_PAGE, 'before' => $f['before']] : ['first' => self::PER_PAGE, 'after' => $f['after'] ?? null]))['products'] ?? [];

        $items = [];
        foreach ($res['nodes'] ?? [] as $p) {
            foreach ($p['variants']['nodes'] ?? [] as $v) {
                $variant = (string) ($v['title'] ?? '');
                $items[] = [
                    'sku' => trim((string) ($v['sku'] ?? '')),
                    'title' => $p['title'].($variant !== '' && $variant !== 'Default Title' ? ' – '.$variant : ''),
                    'image' => $p['featuredMedia']['preview']['image']['url'] ?? null,
                    'supplier' => ShopifyClient::normalizeSupplier($p['supplier']['value'] ?? null),
                    'price' => isset($v['price']) ? (float) $v['price'] : null,
                    'stock' => max(0, (int) ($v['inventoryQuantity'] ?? 0)),
                ];
            }
        }
        $page = $res['pageInfo'] ?? [];

        return [
            'items' => $items,
            'prev' => ($page['hasPreviousPage'] ?? false) ? $page['startCursor'] : null,
            'next' => ($page['hasNextPage'] ?? false) ? $page['endCursor'] : null,
        ];
    }
}
