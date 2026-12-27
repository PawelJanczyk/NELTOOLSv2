<?php

namespace App\Services\Seo;

use App\Models\DropxlImport;
use App\Models\SeoItem;
use App\Models\SeoSetting;
use App\Models\SyncProduct;
use App\Services\DropXl\DropXlBrandScrubber;
use App\Services\ProductContentBuilder;
use App\Services\ShopifyClient;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Audytor: przegląda cały sklep (tylko odczyt, bez AI) i zapisuje, co jest do poprawy.
 * Wynik poprzedniego audytu jest podmieniany dopiero po udanym przejściu całego sklepu.
 */
class SeoAuditor
{
    public const MIN_DESCRIPTION = 300; // znaków tekstu

    public const MIN_TITLE = 20;

    public const MAX_TITLE = 110;

    /** Kod problemu => nazwa w panelu. */
    public const LABELS = [
        'opis_brak' => 'Brak opisu',
        'opis_krotki' => 'Za krótki opis',
        'opis_duplikat' => 'Taki sam opis jak w innym produkcie',
        'opis_marka' => 'Nazwa hurtowni w opisie',
        'tytul_marka' => 'Nazwa hurtowni lub producenta w tytule',
        'tytul_duplikat' => 'Taki sam tytuł jak w innym produkcie',
        'tytul_krotki' => 'Za krótki tytuł',
        'tytul_dlugi' => 'Za długi tytuł',
        'tytul_wymiary' => 'Trzy wymiary w tytule zamiast cech',
        'google_opis' => 'Brak opisu do wyników Google',
        'alt' => 'Zdjęcia bez opisu (alt)',
        'link' => 'Link prowadzi do nieistniejącej lub wyłączonej strony',
    ];

    /** Waga problemu przy wyborze produktów dla redaktora (0 = redaktor tego nie poprawia). */
    private const WEIGHTS = [
        'opis_brak' => 5, 'opis_krotki' => 3, 'opis_duplikat' => 3, 'opis_marka' => 0,
        'tytul_marka' => 4, 'tytul_duplikat' => 2, 'tytul_krotki' => 2, 'tytul_dlugi' => 2, 'tytul_wymiary' => 2,
        'google_opis' => 1, 'alt' => 1, 'link' => 0,
    ];

    /** Produkty kupowane po dokładnym rozmiarze: tu trzy wymiary w tytule są potrzebne. */
    private const BY_SIZE = '/\b(gabion|plandek|pokrow|mat[aęy]\b|blat\b|blaty\b)/iu';

    private const MAX_PAGES = 600;

    private const MAKERS = '/\b(vasagle|songmics|songmicshome|feandrea)\b/iu';

    public function __construct(
        private readonly ShopifyClient $shopify,
        private readonly DropXlBrandScrubber $scrubber,
    ) {}

    /** @return array{checked: array<string, int>, issues: array<string, int>, notes: array<int, string>} */
    public function run(?callable $log = null): array
    {
        $log ??= fn (string $m) => null;
        if (! $this->shopify->isConfigured()) {
            throw new RuntimeException('Shopify nie jest skonfigurowane, nie mogę sprawdzić sklepu.');
        }

        $costs = $this->costs();
        $rows = [];
        $links = [];        // numer wiersza => linki do sprawdzenia
        $titles = $texts = []; // skrót => numery wierszy
        $handles = ['products' => [], 'collections' => ['all' => true]];
        $checked = ['product' => 0, 'collection' => 0, 'page' => 0, 'article' => 0];
        $notes = [];

        $add = function (array $row, ?string $html) use (&$rows, &$links, &$checked): int {
            $rows[] = $row;
            $i = array_key_last($rows);
            $checked[$row['kind']]++;
            if (($found = self::internalLinks($html)) !== []) {
                $links[$i] = $found;
            }

            return $i;
        };

        foreach ($this->pages('products', self::PRODUCTS) as $n) {
            $handles['products'][$n['handle']] = true;
            $html = (string) ($n['descriptionHtml'] ?? '');
            $text = self::plainText(self::stripBoilerplate($html));
            $title = trim((string) $n['title']);
            $price = (float) ($n['variants']['nodes'][0]['price'] ?? 0);
            $i = $add([
                'kind' => 'product', 'shopify_id' => $n['id'], 'handle' => $n['handle'], 'title' => mb_substr($title, 0, 500),
                'product_type' => trim((string) ($n['productType'] ?? '')) ?: null, 'price' => $price,
                'stock' => (int) ($n['totalInventory'] ?? 0), 'profit' => self::profit($price, $costs[$n['id']] ?? null),
                'issues' => $this->productIssues($title, $html, $text, $n),
            ], $html);
            $titles[md5(mb_strtolower($title))][] = $i;
            if (mb_strlen($text) >= 40) {
                $texts[md5(mb_strtolower($text))][] = $i;
            }
        }
        $log('Produkty: '.$checked['product']);

        foreach ($this->pages('collections', self::COLLECTIONS) as $n) {
            $handles['collections'][$n['handle']] = true;
            $html = (string) ($n['descriptionHtml'] ?? '');
            $issues = [];
            $length = mb_strlen(self::plainText($html));
            if ($length < 40) {
                $issues['opis_brak'] = '';
            } elseif ($length < self::MIN_DESCRIPTION) {
                $issues['opis_krotki'] = $length.' znaków';
            }
            if (trim((string) ($n['seo']['description'] ?? '')) === '') {
                $issues['google_opis'] = '';
            }
            $add(['kind' => 'collection', 'shopify_id' => $n['id'], 'handle' => $n['handle'], 'title' => $n['title'],
                'product_type' => null, 'price' => null, 'stock' => null, 'profit' => null, 'issues' => $issues], $html);
        }

        // Strony i poradniki wymagają osobnego uprawnienia aplikacji. Bez niego reszta audytu działa dalej.
        foreach (['pages' => ['page', self::PAGES], 'articles' => ['article', self::ARTICLES]] as $root => [$kind, $query]) {
            try {
                foreach ($this->pages($root, $query) as $n) {
                    $handle = $kind === 'article' ? ($n['blog']['handle'] ?? '').'/'.$n['handle'] : $n['handle'];
                    $add(['kind' => $kind, 'shopify_id' => $n['id'], 'handle' => $handle, 'title' => $n['title'],
                        'product_type' => null, 'price' => null, 'stock' => null, 'profit' => null, 'issues' => []], (string) ($n['body'] ?? ''));
                }
            } catch (Throwable $e) {
                if (! preg_match('/ACCESS_DENIED|access denied/i', $e->getMessage())) {
                    throw $e;
                }
                $notes[] = $kind === 'page'
                    ? 'Linki na stronach informacyjnych nie są sprawdzane: aplikacja Shopify nie ma uprawnienia read_content.'
                    : 'Linki w poradnikach nie są sprawdzane: aplikacja Shopify nie ma uprawnienia read_content.';
            }
        }

        foreach (['tytul_duplikat' => $titles, 'opis_duplikat' => $texts] as $code => $groups) {
            foreach ($groups as $group) {
                if (count($group) > 1) {
                    foreach ($group as $i) {
                        $rows[$i]['issues'][$code] = 'razem '.count($group).' produktów';
                    }
                }
            }
        }
        foreach ($links as $i => $found) {
            $broken = array_filter($found, fn (array $l) => ! isset($handles[$l[0]][$l[1]]));
            if ($broken !== []) {
                $rows[$i]['issues']['link'] = implode(', ', array_unique(array_map(fn ($l) => '/'.$l[0].'/'.$l[1], $broken)));
            }
        }

        $counts = [];
        $save = [];
        foreach ($rows as $row) {
            if ($row['issues'] === []) {
                continue;
            }
            foreach (array_keys($row['issues']) as $code) {
                $counts[$code] = ($counts[$code] ?? 0) + 1;
            }
            $row['score'] = $row['kind'] === 'product' ? self::score($row['issues'], (float) $row['profit'], (int) $row['stock']) : 0;
            $row['issues'] = json_encode($row['issues'], JSON_UNESCAPED_UNICODE);
            $save[] = $row;
        }
        DB::transaction(function () use ($save): void {
            SeoItem::query()->delete();
            foreach (array_chunk($save, 100) as $chunk) {
                SeoItem::insert($chunk);
            }
        });

        $summary = ['checked' => $checked, 'issues' => $counts, 'notes' => $notes];
        SeoSetting::current()->update(['last_audit_at' => now(), 'last_summary' => $summary]);
        $log('Pozycje do poprawy: '.count($save));

        return $summary;
    }

    /** @return array<string, string> */
    private function productIssues(string $title, string $html, string $text, array $n): array
    {
        $issues = [];
        $length = mb_strlen($text);
        if ($length < 40) {
            $issues['opis_brak'] = '';
        } elseif ($length < self::MIN_DESCRIPTION) {
            $issues['opis_krotki'] = $length.' znaków';
        }
        if ($this->scrubber->containsBrand(self::stripBoilerplate($html))) {
            $issues['opis_marka'] = '';
        }
        if ($this->scrubber->containsBrand($title) || preg_match(self::MAKERS, $title)) {
            $issues['tytul_marka'] = '';
        }
        $titleLength = mb_strlen($title);
        if ($titleLength < self::MIN_TITLE) {
            $issues['tytul_krotki'] = $titleLength.' znaków';
        } elseif ($titleLength > self::MAX_TITLE) {
            $issues['tytul_dlugi'] = $titleLength.' znaków';
        }
        if (preg_match('/\d+(?:[.,]\d+)?\s*[x×]\s*\d+(?:[.,]\d+)?\s*[x×]\s*\d+/iu', $title)
            && ! preg_match(self::BY_SIZE, $title)) {
            $issues['tytul_wymiary'] = '';
        }
        if (trim((string) ($n['seo']['description'] ?? '')) === '') {
            $issues['google_opis'] = '';
        }
        $noAlt = count(array_filter($n['media']['nodes'] ?? [],
            fn ($m) => ($m['mediaContentType'] ?? '') === 'IMAGE' && trim((string) ($m['alt'] ?? '')) === ''));
        if ($noAlt > 0) {
            $issues['alt'] = (string) $noAlt;
        }

        return $issues;
    }

    /** @param array<string, string> $issues */
    public static function score(array $issues, float $profit, int $stock): float
    {
        $weight = array_sum(array_intersect_key(self::WEIGHTS, $issues));

        return $stock > 0 ? round(max(0, $profit) * $weight, 2) : 0.0;
    }

    /** Szacowany zysk na sztuce: cena minus koszt zakupu, a bez kosztu wg marż podanych przez Pawła (jak w agencie reklamowym). */
    public static function profit(float $price, ?float $cost): float
    {
        if ($cost !== null && $cost > 0) {
            return round($price - $cost, 2);
        }
        if ($price <= 200) {
            return round(min(70, $price * 0.4), 2);
        }

        return $price <= 300 ? 100.0 : round(max(100, $price * 0.17), 2);
    }

    /** @return array<string, float> id produktu => koszt zakupu brutto */
    private function costs(): array
    {
        $out = [];
        // Trzy ostatnie synchronizacje, bo ostatnia mogła być częściowa. Nowsza nadpisuje starszą.
        $base = SyncProduct::whereNotNull('shopify_product_id')->where('purchase_price', '>', 0);
        $runs = (clone $base)->distinct()->orderByDesc('sync_run_id')->limit(3)->pluck('sync_run_id');
        foreach ($runs->reverse() as $run) {
            foreach ((clone $base)->where('sync_run_id', $run)->pluck('purchase_price', 'shopify_product_id') as $id => $cost) {
                $out[$id] = (float) $cost;
            }
        }
        foreach (DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')->where('b2b_price', '>', 0)
            ->pluck('b2b_price', 'shopify_product_id') as $id => $net) {
            $out[$id] = (float) $net * 1.23;
        }

        return $out;
    }

    /** Stopka GPSR (producent, link do karty) i stały dopisek sklepu nie są treścią opisu. */
    public static function stripBoilerplate(string $html): string
    {
        $html = preg_replace('#<p\b[^>]*>\s*Informacje o bezpieczeństwie produktu \(GPSR\).*?</p>#isu', '', $html) ?? $html;

        return str_replace([ProductContentBuilder::BRAND_LINE, e(ProductContentBuilder::BRAND_LINE)], '', $html);
    }

    public static function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0', $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }

    /** @return array<int, array{0: string, 1: string}> linki do produktów i kolekcji naszego sklepu */
    public static function internalLinks(?string $html): array
    {
        preg_match_all('#href\s*=\s*["\'](?:https?://(?:www\.)?nelhome\.pl)?/([^"\'?\#]*)#iu', (string) $html, $m);
        $out = [];
        foreach ($m[1] as $path) {
            if (preg_match('#(?:^|/)(products|collections)/([^/]+)(?:/products/([^/]+))?#u', $path, $p)) {
                $out[] = isset($p[3]) ? ['products', rawurldecode($p[3])] : [$p[1], rawurldecode($p[2])];
            }
        }

        return $out;
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function pages(string $root, string $query): \Generator
    {
        $cursor = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->shopify->graphql($query, ['after' => $cursor]);
            $conn = $data[$root] ?? throw new RuntimeException("Shopify nie zwróciło danych: {$root}.");
            yield from array_values($conn['nodes'] ?? []);
            if (! ($conn['pageInfo']['hasNextPage'] ?? false)) {
                return;
            }
            $cursor = $conn['pageInfo']['endCursor'];
        }

        throw new RuntimeException("Sklep ma więcej pozycji ({$root}), niż audytor potrafi sprawdzić.");
    }

    // Tylko to, co widać w sklepie internetowym: w Shopify są setki nieopublikowanych kategorii z importu.
    private const PRODUCTS = <<<'GQL'
    query($after: String) {
      products(first: 25, after: $after, query: "status:active AND published_status:published") {
        pageInfo { hasNextPage endCursor }
        nodes {
          id title handle productType totalInventory descriptionHtml
          seo { description }
          media(first: 10) { nodes { alt mediaContentType } }
          variants(first: 1) { nodes { price } }
        }
      }
    }
    GQL;

    private const COLLECTIONS = <<<'GQL'
    query($after: String) {
      collections(first: 50, after: $after, query: "published_status:published") {
        pageInfo { hasNextPage endCursor }
        nodes { id title handle descriptionHtml seo { description } }
      }
    }
    GQL;

    private const PAGES = <<<'GQL'
    query($after: String) {
      pages(first: 50, after: $after) {
        pageInfo { hasNextPage endCursor }
        nodes { id title handle body }
      }
    }
    GQL;

    private const ARTICLES = <<<'GQL'
    query($after: String) {
      articles(first: 50, after: $after) {
        pageInfo { hasNextPage endCursor }
        nodes { id title handle body blog { handle } }
      }
    }
    GQL;
}
