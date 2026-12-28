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

    /** @return array<string, array{name: string, count: int}> numer kolekcji => nazwa i liczba produktów */
    public function categories(): array
    {
        return Cache::remember('neltools:allegro_shop_categories', 3600, function () {
            $out = [];
            $cursor = null;
            do {
                $c = $this->shopify->graphql('query($cursor: String) { collections(first: 250, after: $cursor, sortKey: TITLE) { pageInfo { hasNextPage endCursor } nodes { id title productsCount { count } } } }',
                    ['cursor' => $cursor])['collections'] ?? [];
                foreach ($c['nodes'] ?? [] as $n) {
                    if (($count = (int) ($n['productsCount']['count'] ?? 0)) > 0) {
                        $out[(string) preg_replace('/\D/', '', $n['id'])] = ['name' => trim($n['title']), 'count' => $count];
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
        // znaki składni wyszukiwarki Shopify zamieniamy na spacje; każde słowo musi wystąpić
        $words = array_values(array_filter(array_map(fn ($w) => ltrim($w, '-'), preg_split('/\s+/u', preg_replace('/[^\p{L}\p{N}\-.,]+/u', ' ', (string) ($f['q'] ?? '')))),
            fn ($w) => $w !== '' && ! in_array(strtoupper($w), ['AND', 'OR', 'NOT'], true)));
        if (! empty($f['category'])) {
            return $this->fromCategory($f, $words, $reserve);
        }

        $query = array_merge(['status:active'], ($f['in_stock'] ?? false) ? ['inventory_total:>'.$reserve] : [], $words);
        [$sort, $reverse] = match ($f['sort'] ?? 'title') {
            'newest' => ['CREATED_AT', true],
            'stock' => ['INVENTORY_TOTAL', true],
            default => ['TITLE', false],
        };
        $res = $this->fetch(['q' => implode(' AND ', $query), 'sort' => $sort, 'reverse' => $reverse]
            + (! empty($f['before']) ? ['last' => self::PER_PAGE, 'before' => $f['before']] : ['first' => self::PER_PAGE, 'after' => $f['after'] ?? null]));

        return [
            'items' => $res['items'],
            'prev' => ($res['page']['hasPreviousPage'] ?? false) ? $res['page']['startCursor'] : null,
            'next' => ($res['page']['hasNextPage'] ?? false) ? $res['page']['endCursor'] : null,
        ];
    }

    /**
     * Shopify zwraca pusty wynik, gdy filtr kolekcji połączy się ze stanem albo szukanym słowem,
     * więc pobieramy całą kategorię i filtrujemy ją tutaj. Zamiast kursora jest numer pierwszego produktu.
     *
     * @param array<int, string> $words
     */
    private function fromCategory(array $f, array $words, int $reserve): array
    {
        $id = preg_replace('/\D/', '', $f['category']);
        $all = collect(Cache::remember('neltools:allegro_category_v2:'.$id, 600, function () use ($id) {
            $items = [];
            $cursor = null;
            do {
                $res = $this->fetch(['q' => 'status:active AND collection_id:'.$id, 'sort' => 'TITLE', 'reverse' => false, 'first' => 50, 'after' => $cursor]);
                array_push($items, ...$res['items']);
                $cursor = $res['page']['endCursor'] ?? null;
            } while ($res['page']['hasNextPage'] ?? false);

            return $items;
        }))->filter(fn ($i) => (! ($f['in_stock'] ?? false) || $i['stock'] > $reserve)
            && collect($words)->every(fn ($w) => mb_stripos($i['title'].' '.$i['sku'], $w) !== false));
        $all = match ($f['sort'] ?? 'title') {
            'newest' => $all->sortByDesc('created'),
            'stock' => $all->sortByDesc('stock'),
            default => $all,
        };
        $start = max(0, (int) (($f['before'] ?? null) ?: ($f['after'] ?? 0)));

        return [
            'items' => $all->slice($start, self::PER_PAGE)->values()->all(),
            'prev' => $start > 0 ? (string) max(0, $start - self::PER_PAGE) : null,
            'next' => $all->count() > $start + self::PER_PAGE ? (string) ($start + self::PER_PAGE) : null,
        ];
    }

    /** @return array{items: array<int, array>, page: array} */
    private function fetch(array $vars): array
    {
        $res = $this->shopify->graphql(<<<'GQL'
        query($q: String!, $first: Int, $after: String, $last: Int, $before: String, $sort: ProductSortKeys, $reverse: Boolean) {
          products(first: $first, after: $after, last: $last, before: $before, query: $q, sortKey: $sort, reverse: $reverse) {
            pageInfo { hasNextPage hasPreviousPage startCursor endCursor }
            nodes {
              title createdAt
              featuredMedia { preview { image { url } } }
              supplier: metafield(namespace: "nelhome", key: "supplier") { value }
              variants(first: 10) { nodes { sku barcode title price inventoryQuantity } }
            }
          }
        }
        GQL, $vars)['products'] ?? [];

        $items = [];
        foreach ($res['nodes'] ?? [] as $p) {
            foreach ($p['variants']['nodes'] ?? [] as $v) {
                $variant = (string) ($v['title'] ?? '');
                $items[] = [
                    'sku' => trim((string) ($v['sku'] ?? '')),
                    'ean' => preg_replace('/\D/', '', (string) ($v['barcode'] ?? '')),
                    'title' => $p['title'].($variant !== '' && $variant !== 'Default Title' ? ' – '.$variant : ''),
                    'image' => $p['featuredMedia']['preview']['image']['url'] ?? null,
                    'price' => isset($v['price']) ? (float) $v['price'] : null,
                    'stock' => max(0, (int) ($v['inventoryQuantity'] ?? 0)),
                    'created' => (string) ($p['createdAt'] ?? ''),
                ];
            }
        }

        return ['items' => $items, 'page' => $res['pageInfo'] ?? []];
    }
}
