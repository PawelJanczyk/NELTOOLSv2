<?php

namespace App\Services\Social;

use App\Models\DropxlImport;
use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Models\TrendReport;
use App\Services\ShopifyClient;
use RuntimeException;

/**
 * Wybiera produkty do postów (tylko odczyt ze Shopify).
 *
 * Warunki: produkt aktywny, ma zdjęcie, stan > 3 (ustawienie), nie był w poście przez ostatnie N dni.
 * Punkty: wyższy narzut (DropXL: cena / hurt brutto), promocja (przekreślona cena), temat z zakładki Trendy,
 * do tego trochę losowości, żeby posty się nie powtarzały. W jednej partii różne rodzaje produktów.
 */
class SocialProductPicker
{
    private const MAX_PAGES = 40; // 40 × 100 = do 4000 aktywnych produktów

    /** @var array<int, array<string, mixed>>|null */
    private ?array $cache = null;

    public function __construct(private readonly ShopifyClient $shopify) {}

    /**
     * @param array<int, string> $excludeIds   produkty już wybrane w tej partii
     * @param array<int, string> $excludeTypes rodzaje produktów już użyte w tej partii
     * @return array<string, mixed>|null
     */
    public function pick(SocialSetting $s, array $excludeIds = [], array $excludeTypes = []): ?array
    {
        $candidates = $this->rank($s);
        $excludeIds = array_flip($excludeIds);
        $excludeTypes = array_flip(array_map('mb_strtolower', $excludeTypes));

        $fallback = null;
        foreach ($candidates as $c) {
            if (isset($excludeIds[$c['id']])) {
                continue;
            }
            if (isset($excludeTypes[mb_strtolower($c['type_key'])])) {
                $fallback ??= $c;

                continue;
            }

            return $c;
        }

        return $fallback;
    }

    /** @return array<int, array<string, mixed>> kandydaci od najlepszego */
    public function rank(SocialSetting $s): array
    {
        $products = $this->fetch($s);

        $recent = SocialPost::where('post_date', '>=', now()->subDays(max(1, (int) $s->repeat_days))->toDateString())
            ->whereNotIn('status', ['replaced'])
            ->pluck('shopify_product_id')->flip();

        $dropxl = DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')
            ->where('b2b_price', '>', 0)->pluck('b2b_price', 'shopify_product_id');

        $trendTerms = $this->trendTerms();

        $out = [];
        foreach ($products as $p) {
            if (isset($recent[$p['id']]) || $p['image'] === null || $p['price'] <= 0 || $p['stock'] < (int) $s->min_stock) {
                continue;
            }
            $score = 0.0;
            $why = [];

            $markup = null;
            if (isset($dropxl[$p['id']])) {
                $gross = (float) $dropxl[$p['id']] * 1.23;
                $markup = round(($p['price'] / $gross - 1) * 100, 1);
                $score += max(0.0, min($markup, 50.0));
                $why[] = "narzut {$markup}%";
            } else {
                $score += 15; // np. Songmics — marży nie znamy, traktujemy jak średnią
            }

            if ($p['compare_at'] !== null && $p['compare_at'] > $p['price']) {
                $pct = (int) round((1 - $p['price'] / $p['compare_at']) * 100);
                $score += 10 + min($pct, 40) / 2;
                $why[] = "promocja -{$pct}%";
            }

            $title = mb_strtolower($p['title']);
            foreach ($trendTerms as $term) {
                if (mb_strlen($term) >= 4 && str_contains($title, $term)) {
                    $score += 20;
                    $why[] = "trend: {$term}";
                    break;
                }
            }

            if ($p['stock'] >= 10) {
                $score += 5;
            }

            $score += random_int(0, 1500) / 100; // różnorodność

            $out[] = $p + ['markup' => $markup, 'score' => round($score, 2), 'reason' => $why === [] ? 'dobry stan i zdjęcie' : implode(', ', $why)];
        }

        usort($out, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetch(SocialSetting $s): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        if (! $this->shopify->isConfigured()) {
            throw new RuntimeException('Shopify nie jest skonfigurowane — nie mogę pobrać produktów.');
        }

        $query = <<<'GQL'
        query($q: String!, $after: String) {
          products(first: 100, after: $after, query: $q) {
            pageInfo { hasNextPage endCursor }
            nodes {
              id title handle productType totalInventory
              description(truncateAt: 700)
              featuredMedia { preview { image { url } } }
              variants(first: 1) { nodes { price compareAtPrice } }
              supplier: metafield(namespace: "nelhome", key: "supplier") { value }
            }
          }
        }
        GQL;

        $min = max(1, (int) $s->min_stock);
        $items = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->shopify->graphql($query, ['q' => 'status:active inventory_total:>'.($min - 1), 'after' => $cursor]);
            $conn = $data['products'] ?? null;
            if ($conn === null) {
                break;
            }
            foreach ($conn['nodes'] ?? [] as $n) {
                $v = $n['variants']['nodes'][0] ?? [];
                $title = trim((string) ($n['title'] ?? ''));
                $type = trim((string) ($n['productType'] ?? ''));
                $items[] = [
                    'id' => (string) $n['id'],
                    'title' => $title,
                    'handle' => (string) ($n['handle'] ?? ''),
                    'type' => $type,
                    // rodzaj do różnicowania partii: typ produktu albo pierwsze słowo tytułu („Stolik”, „Sofa”)
                    'type_key' => $type !== '' ? $type : (preg_split('/[\s,]+/u', $title)[0] ?? ''),
                    'description' => trim((string) ($n['description'] ?? '')),
                    'image' => $n['featuredMedia']['preview']['image']['url'] ?? null,
                    'price' => (float) ($v['price'] ?? 0),
                    'compare_at' => isset($v['compareAtPrice']) && $v['compareAtPrice'] !== null ? (float) $v['compareAtPrice'] : null,
                    'stock' => (int) ($n['totalInventory'] ?? 0),
                    'supplier' => ShopifyClient::normalizeSupplier($n['supplier']['value'] ?? null),
                ];
            }
            if (! ($conn['pageInfo']['hasNextPage'] ?? false)) {
                break;
            }
            $cursor = $conn['pageInfo']['endCursor'];
        }

        return $this->cache = $items;
    }

    /** @return array<int, string> frazy z ostatniego raportu Trendy */
    private function trendTerms(): array
    {
        $report = TrendReport::with('topics')->where('status', 'completed')
            ->where('created_at', '>=', now()->subDays(7))->latest('id')->first();
        $terms = [];
        foreach ($report?->topics ?? [] as $t) {
            if ($t->direction === 'rosnie') {
                foreach ((array) $t->search_terms as $term) {
                    $terms[] = mb_strtolower(trim((string) $term));
                }
            }
        }

        return array_values(array_unique(array_filter($terms)));
    }
}
