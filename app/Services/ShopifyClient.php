<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Klient Shopify Admin API (GraphQL).
 *
 * Zasady:
 * - Odczyty działają zawsze.
 * - KAŻDY zapis przechodzi przez guardWrites() — przy SHOPIFY_ENABLE_WRITES=false
 *   rzucany jest wyjątek, więc fizycznie nie da się nic zmienić w sklepie.
 * - Obsługa paginacji cursor-based i throttlingu (retry z odczekaniem).
 */
class ShopifyClient
{
    /** Metapole z ukrytym oznaczeniem dostawcy produktu (np. "songmics", "dropxl"). */
    public const SUPPLIER_NAMESPACE = 'nelhome';

    public const SUPPLIER_KEY = 'supplier';

    public function __construct(private readonly ShopifyTokenManager $tokens)
    {
    }

    public function isConfigured(): bool
    {
        return (bool) config('neltools.shopify.shop_domain')
            && (bool) $this->tokens->currentToken();
    }

    public function writesEnabled(): bool
    {
        return (bool) config('neltools.shopify.enable_writes');
    }

    /**
     * Pobiera WSZYSTKIE warianty produktów ze sklepu (z paginacją).
     * Zwraca płaską listę wariantów — to na nich porównujemy SKU/EAN.
     *
     * @return array<int, array{
     *   product_id: string, variant_id: string, inventory_item_id: ?string,
     *   sku: ?string, barcode: ?string, price: ?float, compare_at_price: ?float,
     *   inventory_quantity: ?int, title: string, product_title: string,
     *   status: string, handle: string
     * }>
     */
    public function fetchAllVariants(?callable $onPage = null): array
    {
        $query = <<<'GQL'
        query($cursor: String) {
          productVariants(first: 250, after: $cursor) {
            pageInfo { hasNextPage endCursor }
            nodes {
              id
              sku
              barcode
              price
              compareAtPrice
              inventoryQuantity
              title
              inventoryItem { id }
              product { id title status handle vendor tags featuredMedia { id } supplier: metafield(namespace: "nelhome", key: "supplier") { value } }
            }
          }
        }
        GQL;

        $variants = [];
        $cursor = null;
        $page = 0;

        do {
            $data = $this->graphql($query, ['cursor' => $cursor]);
            $connection = $data['productVariants'] ?? null;

            if ($connection === null) {
                throw new RuntimeException('Nieoczekiwana odpowiedź Shopify (brak productVariants).');
            }

            foreach ($connection['nodes'] as $node) {
                $variants[] = [
                    'product_id' => $node['product']['id'],
                    'variant_id' => $node['id'],
                    'inventory_item_id' => $node['inventoryItem']['id'] ?? null,
                    'sku' => $node['sku'] !== '' ? $node['sku'] : null,
                    'barcode' => ($node['barcode'] ?? '') !== '' ? preg_replace('/\D/', '', $node['barcode']) : null,
                    'price' => isset($node['price']) ? (float) $node['price'] : null,
                    'compare_at_price' => isset($node['compareAtPrice']) ? (float) $node['compareAtPrice'] : null,
                    'inventory_quantity' => $node['inventoryQuantity'] ?? null,
                    'title' => $node['title'] ?? '',
                    'product_title' => $node['product']['title'] ?? '',
                    'status' => $node['product']['status'] ?? 'UNKNOWN',
                    'handle' => $node['product']['handle'] ?? '',
                    'vendor' => $node['product']['vendor'] ?? '',
                    'tags' => $node['product']['tags'] ?? [],
                    // null = pole nieobecne w odpowiedzi (nie wiadomo), false = brak zdjęć
                    'has_image' => array_key_exists('featuredMedia', $node['product']) ? $node['product']['featuredMedia'] !== null : null,
                    // Ukryte oznaczenie dostawcy (metapole nelhome.supplier), np. "songmics".
                    'supplier' => self::normalizeSupplier($node['product']['supplier']['value'] ?? null),
                ];
            }

            $page++;
            if ($onPage !== null) {
                $onPage($page, count($variants));
            }

            $cursor = $connection['pageInfo']['endCursor'] ?? null;
            $hasNext = (bool) ($connection['pageInfo']['hasNextPage'] ?? false);
        } while ($hasNext);

        return $variants;
    }

    /** Aktualizacja stanu magazynowego (absolutna wartość) dla inventory item. */
    /**
     * Ustawia bezwzględny stan magazynowy.
     *
     * @param int|null $changeFromQuantity  obecny stan (compare-and-swap).
     *   null = pomiń sprawdzanie (opt-out) — użyj, gdy po prostu chcesz ustawić wartość
     *   niezależnie od bieżącego stanu (np. zerowanie sierot).
     */
    public function setInventoryQuantity(string $inventoryItemId, int $quantity, ?int $changeFromQuantity = null): array
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($input: InventorySetQuantitiesInput!, $idempotencyKey: String!) {
          inventorySetQuantities(input: $input) @idempotent(key: $idempotencyKey) {
            inventoryAdjustmentGroup { createdAt }
            userErrors { field message }
          }
        }
        GQL;

        $locationId = config('neltools.shopify.location_id');
        if (! $locationId || ! preg_match('#^gid://shopify/Location/\d+$#', (string) $locationId)) {
            throw new RuntimeException(
                'Nieprawidłowy SHOPIFY_LOCATION_ID: "'.$locationId.'". '
                .'Oczekiwano formatu gid://shopify/Location/123456. Sprawdź .env.'
            );
        }

        // API 2026-04 wymaga changeFromQuantity w każdej pozycji (compare-and-swap).
        // Pole ignoreCompareQuantity zostało usunięte w 2026-04 — opt-out to changeFromQuantity=null.
        $qty = [
            'inventoryItemId' => $inventoryItemId,
            'locationId' => $locationId,
            'quantity' => $quantity,
            'changeFromQuantity' => $changeFromQuantity,
        ];

        $data = $this->graphql($mutation, [
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'quantities' => [$qty],
            ],
            // Klucz idempotencji wymagany w 2026-04. Deterministyczny z danych operacji,
            // by ewentualne ponowienie tej samej zmiany nie zdublowało korekty.
            'idempotencyKey' => substr(hash('sha256', $inventoryItemId.'|'.$quantity.'|'.($changeFromQuantity ?? 'null').'|'.date('YmdHi')), 0, 40),
        ]);

        $errors = $data['inventorySetQuantities']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
    }

    /** Aktualizacja ceny wariantu. */
    /**
     * Aktualizuje cenę wariantu i opcjonalnie compare_at_price.
     *
     * @param float|null $compareAtPrice cena "przed" (przekreślona)
     * @param bool $touchCompareAt gdy true, compareAtPrice jest ustawiane
     *   (na wartość lub czyszczone gdy null). Gdy false, pole nie jest dotykane.
     */
    public function updateVariantPrice(string $productId, string $variantId, float $price, ?float $compareAtPrice = null, bool $touchCompareAt = false): array
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
          productVariantsBulkUpdate(productId: $productId, variants: $variants) {
            userErrors { field message }
          }
        }
        GQL;

        $variant = ['id' => $variantId, 'price' => number_format($price, 2, '.', '')];
        if ($touchCompareAt) {
            // null → wyczyść przekreślenie (koniec promocji); wartość → ustaw
            $variant['compareAtPrice'] = $compareAtPrice !== null
                ? number_format($compareAtPrice, 2, '.', '')
                : null;
        } elseif ($compareAtPrice !== null) {
            $variant['compareAtPrice'] = number_format($compareAtPrice, 2, '.', '');
        }

        $data = $this->graphql($mutation, ['productId' => $productId, 'variants' => [$variant]]);

        $errors = $data['productVariantsBulkUpdate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
    }

    /** Dodaje tag do produktu (idempotentnie). */
    public function addProductTags(string $productId, array $tags): void
    {
        if ($tags === []) {
            return;
        }
        $this->guardWrites();
        $mutation = <<<'GQL'
        mutation($id: ID!, $tags: [String!]!) {
          tagsAdd(id: $id, tags: $tags) { userErrors { field message } }
        }
        GQL;
        $data = $this->graphql($mutation, ['id' => $productId, 'tags' => array_values($tags)]);
        $errors = $data['tagsAdd']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (tagsAdd): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    /** Usuwa tag z produktu (idempotentnie). */
    public function removeProductTags(string $productId, array $tags): void
    {
        if ($tags === []) {
            return;
        }
        $this->guardWrites();
        $mutation = <<<'GQL'
        mutation($id: ID!, $tags: [String!]!) {
          tagsRemove(id: $id, tags: $tags) { userErrors { field message } }
        }
        GQL;
        $data = $this->graphql($mutation, ['id' => $productId, 'tags' => array_values($tags)]);
        $errors = $data['tagsRemove']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (tagsRemove): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    /** Wykonuje zapytanie GraphQL z obsługą throttlingu. */
    public function graphql(string $query, array $variables = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Shopify nie jest skonfigurowane (SHOPIFY_SHOP_DOMAIN / SHOPIFY_ADMIN_ACCESS_TOKEN).');
        }

        $domain = config('neltools.shopify.shop_domain');
        $version = config('neltools.shopify.api_version', '2026-04');
        $url = "https://{$domain}/admin/api/{$version}/graphql.json";

        $token = $this->tokens->currentToken();
        $refreshed = false;

        $attempts = 0;
        do {
            $attempts++;
            $payload = ['query' => $query];
            if ($variables !== []) {
                $payload['variables'] = $variables;
            }

            /** @var Response $response */
            $response = Http::withHeaders([
                'X-Shopify-Access-Token' => $token,
                'Content-Type' => 'application/json',
            ])->timeout(60)->post($url, $payload);

            // Token wygasł/nieprawidłowy → spróbuj odnowić raz i ponów.
            if ($response->status() === 401 && ! $refreshed && $this->tokens->canRefresh()) {
                $token = $this->tokens->refresh();
                $refreshed = true;
                continue;
            }

            if ($response->status() === 429 && $attempts < 5) {
                sleep((int) ($response->header('Retry-After') ?: 2));
                continue;
            }

            break;
        } while (true);

        if ($response->failed()) {
            $hint = ($response->status() === 401 && ! $this->tokens->canRefresh())
                ? ' (dodaj SHOPIFY_CLIENT_ID i SHOPIFY_CLIENT_SECRET do .env, aby token odnawiał się automatycznie)'
                : '';
            throw new RuntimeException("Shopify HTTP {$response->status()}: ".mb_substr($response->body(), 0, 500).$hint);
        }

        $json = $response->json();

        if (isset($json['errors'])) {
            // Throttled na poziomie GraphQL — odczekaj i spróbuj ponownie raz
            $isThrottled = collect($json['errors'])->contains(
                fn ($e) => ($e['extensions']['code'] ?? '') === 'THROTTLED'
            );
            if ($isThrottled && $attempts < 5) {
                sleep(2);

                return $this->graphql($query, $variables);
            }

            throw new RuntimeException('Shopify GraphQL errors: '.json_encode($json['errors'], JSON_UNESCAPED_UNICODE));
        }

        return $json['data'] ?? [];
    }

    /**
     * Tworzy nowy produkt w Shopify wraz z wariantem, ceną, stanem, zdjęciami i statusem.
     *
     * @param array{
     *   title: string, body_html: ?string, vendor: ?string, product_type: ?string,
     *   tags: array<int,string>, status: string, sku: string, barcode: ?string,
     *   price: float, compare_at_price: ?float, inventory: int, images: array<int,string>,
     *   category_id: ?string
     * } $data
     * @return array{product_id: string, variant_id: string, handle: string}
     */
    public function createProduct(array $data): array
    {
        $this->guardWrites();

        $locationId = config('neltools.shopify.location_id');
        if (! $locationId || ! preg_match('#^gid://shopify/Location/\d+$#', (string) $locationId)) {
            throw new RuntimeException(
                'Nieprawidłowy SHOPIFY_LOCATION_ID: "'.$locationId.'" — nie można ustawić stanu nowego produktu. '
                .'Oczekiwano gid://shopify/Location/123456.'
            );
        }

        $mutation = <<<'GQL'
        mutation createProduct($input: ProductSetInput!) {
          productSet(synchronous: true, input: $input) {
            product { id handle variants(first: 1) { nodes { id } } }
            userErrors { field message }
          }
        }
        GQL;

        $productInput = [
            'title' => $data['title'],
            'status' => strtoupper($data['status']), // ACTIVE | DRAFT
            'productOptions' => [[
                'name' => 'Title',
                'values' => [['name' => 'Default Title']],
            ]],
            'variants' => [[
                'optionValues' => [['optionName' => 'Title', 'name' => 'Default Title']],
                'sku' => $data['sku'],
                'price' => number_format($data['price'], 2, '.', ''),
                'barcode' => $data['barcode'] ?: null,
                'inventoryItem' => array_filter([
                    'tracked' => true,
                    'measurement' => ($data['weight_kg'] ?? 0) > 0
                        ? ['weight' => ['value' => round((float) $data['weight_kg'], 3), 'unit' => 'KILOGRAMS']]
                        : null,
                ], fn ($v) => $v !== null),
                'inventoryQuantities' => [[
                    'locationId' => $locationId,
                    'name' => 'available',
                    'quantity' => max(0, (int) $data['inventory']),
                ]],
            ]],
        ];

        if (($data['body_html'] ?? null) !== null && $data['body_html'] !== '') {
            $productInput['descriptionHtml'] = $data['body_html'];
        }
        if (($data['vendor'] ?? null)) {
            $productInput['vendor'] = $data['vendor'];
        }
        if (($data['product_type'] ?? null)) {
            $productInput['productType'] = $data['product_type'];
        }
        if (($data['tags'] ?? []) !== []) {
            $productInput['tags'] = $data['tags'];
        }
        if (($data['compare_at_price'] ?? null) !== null) {
            $productInput['variants'][0]['compareAtPrice'] = number_format($data['compare_at_price'], 2, '.', '');
        }
        if (($data['category_id'] ?? null)) {
            // Product Category jako ID taksonomii Shopify (np. "gid://shopify/TaxonomyCategory/hg-10-16")
            $productInput['category'] = $data['category_id'];
        }
        if (($data['images'] ?? []) !== []) {
            $validImages = $this->filterImageUrls($data['images']);
            if ($validImages !== []) {
                $productInput['files'] = array_map(
                    static fn (string $url) => ['originalSource' => $url, 'contentType' => 'IMAGE'],
                    array_slice($validImages, 0, 12),
                );
            }
        }
        if (($data['seo_title'] ?? null) || ($data['seo_description'] ?? null)) {
            $productInput['seo'] = array_filter([
                'title' => $data['seo_title'] ?? null,
                'description' => $data['seo_description'] ?? null,
            ]);
        }
        if (($data['supplier'] ?? null)) {
            // Ukryte oznaczenie dostawcy — klient go nie widzi (metapole bez dostępu ze sklepu).
            $productInput['metafields'] = [[
                'namespace' => self::SUPPLIER_NAMESPACE,
                'key' => self::SUPPLIER_KEY,
                'type' => 'single_line_text_field',
                'value' => self::normalizeSupplier($data['supplier']),
            ]];
        }
        if (($data['collection_ids'] ?? []) !== []) {
            $productInput['collections'] = array_values($data['collection_ids']);
        }

        $result = $this->graphql($mutation, ['input' => $productInput]);

        $errors = $result['productSet']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        $product = $result['productSet']['product'] ?? null;
        if ($product === null) {
            throw new RuntimeException('Shopify nie zwróciło utworzonego produktu.');
        }

        return [
            'product_id' => $product['id'],
            'variant_id' => $product['variants']['nodes'][0]['id'] ?? '',
            'handle' => $product['handle'] ?? '',
        ];
    }

    /**
     * Pobiera wszystkie kolekcje (custom) — mapa nazwa(lowercase) => id.
     * Cache w pamięci na czas przebiegu.
     *
     * @return array<string, string>
     */
    private ?array $collectionCache = null;

    public function fetchCollectionsMap(): array
    {
        if ($this->collectionCache !== null) {
            return $this->collectionCache;
        }

        $query = <<<'GQL'
        query($cursor: String) {
          collections(first: 250, after: $cursor) {
            pageInfo { hasNextPage endCursor }
            nodes { id title }
          }
        }
        GQL;

        $map = [];
        $cursor = null;
        do {
            $data = $this->graphql($query, ['cursor' => $cursor]);
            $conn = $data['collections'] ?? ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]];
            foreach ($conn['nodes'] as $node) {
                $map[mb_strtolower(trim($node['title']))] = $node['id'];
            }
            $cursor = $conn['pageInfo']['endCursor'] ?? null;
            $hasNext = (bool) ($conn['pageInfo']['hasNextPage'] ?? false);
        } while ($hasNext);

        return $this->collectionCache = $map;
    }

    /** Tworzy kolekcję (manualną) o podanej nazwie i zwraca jej ID. */
    public function createCollection(string $title): string
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($input: CollectionInput!) {
          collectionCreate(input: $input) {
            collection { id title }
            userErrors { field message }
          }
        }
        GQL;

        $data = $this->graphql($mutation, ['input' => ['title' => $title]]);
        $errors = $data['collectionCreate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (collection): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        $id = $data['collectionCreate']['collection']['id'] ?? null;
        if ($id === null) {
            throw new RuntimeException('Shopify nie zwróciło utworzonej kolekcji.');
        }

        // aktualizuj cache
        if ($this->collectionCache !== null) {
            $this->collectionCache[mb_strtolower(trim($title))] = $id;
        }

        return $id;
    }

    /**
     * Zwraca ID kolekcji o danej nazwie — tworzy, jeśli nie istnieje.
     */
    public function ensureCollection(string $title): string
    {
        $title = trim($title);
        $map = $this->fetchCollectionsMap();
        $key = mb_strtolower($title);

        return $map[$key] ?? $this->createCollection($title);
    }

    /**
     * Sugeruje kategorię taksonomii Shopify na podstawie tekstu (tytuł/kategoria).
     * Zwraca ID taksonomii (gid) albo null, jeśli brak pewnego dopasowania.
     */
    /**
     * Zwraca listę kandydatów kategorii taksonomii dla frazy — do wyboru przez AI.
     * @return array<int, array{id: string, full_name: string}>
     */
    public function taxonomyCandidates(string $query, int $limit = 8): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $gql = <<<'GQL'
        query($search: String!, $first: Int!) {
          taxonomy {
            categories(search: $search, first: $first) {
              nodes { id name fullName isLeaf }
            }
          }
        }
        GQL;

        try {
            $data = $this->graphql($gql, ['search' => $query, 'first' => $limit]);
            $nodes = $data['taxonomy']['categories']['nodes'] ?? [];
            $out = [];
            foreach ($nodes as $n) {
                // tylko liście — to konkretne kategorie do przypisania
                if (! ($n['isLeaf'] ?? false)) {
                    continue;
                }
                $out[] = ['id' => $n['id'], 'full_name' => $n['fullName'] ?? $n['name']];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    public function suggestTaxonomyCategory(string $query): ?string
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        $gql = <<<'GQL'
        query($search: String!) {
          taxonomy {
            categories(search: $search, first: 10) {
              nodes { id name isLeaf level }
            }
          }
        }
        GQL;

        try {
            $data = $this->graphql($gql, ['search' => $query]);
            $nodes = $data['taxonomy']['categories']['nodes'] ?? [];
            if ($nodes === []) {
                return null;
            }

            // Preferuj kategorię-liść (najbardziej szczegółową) o najwyższym poziomie —
            // Google Merchant lepiej klasyfikuje precyzyjne kategorie.
            usort($nodes, function ($a, $b) {
                $aLeaf = ($a['isLeaf'] ?? false) ? 1 : 0;
                $bLeaf = ($b['isLeaf'] ?? false) ? 1 : 0;
                if ($aLeaf !== $bLeaf) {
                    return $bLeaf <=> $aLeaf;
                }

                return ($b['level'] ?? 0) <=> ($a['level'] ?? 0);
            });

            return $nodes[0]['id'] ?? null;
        } catch (Throwable) {
            return null; // brak taksonomii nie może blokować tworzenia produktu
        }
    }

    /**
     * Szuka w sklepie wariantu o danym SKU albo kodzie EAN (ochrona przed duplikatami).
     *
     * @return array{product_id: string, title: string, status: string, sku: ?string, barcode: ?string}|null
     */
    public function findVariantBySkuOrBarcode(string $sku, ?string $barcode): ?array
    {
        $esc = static fn (string $v): string => str_replace(['\\', '"'], ['\\\\', '\\"'], $v);
        $parts = ['sku:"'.$esc($sku).'"'];
        if ($barcode) {
            $parts[] = 'barcode:"'.$esc($barcode).'"';
        }

        $gql = <<<'GQL'
        query($q: String!) {
          productVariants(first: 5, query: $q) {
            nodes { sku barcode product { id title status } }
          }
        }
        GQL;
        $data = $this->graphql($gql, ['q' => implode(' OR ', $parts)]);
        foreach ($data['productVariants']['nodes'] ?? [] as $n) {
            // wyszukiwarka Shopify bywa nieprecyzyjna — potwierdzamy dokładne dopasowanie
            if (($n['sku'] ?? null) === $sku || ($barcode && ($n['barcode'] ?? null) === $barcode)) {
                return [
                    'product_id' => $n['product']['id'], 'title' => $n['product']['title'],
                    'status' => $n['product']['status'], 'sku' => $n['sku'] ?? null, 'barcode' => $n['barcode'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * Kolekcje RĘCZNE (bez reguł) — tylko do nich można dodawać produkty.
     * Kolekcje automatyczne dobierają produkty same (np. po kategorii lub tagu).
     *
     * @return array<string, string>  tytuł (małe litery) => gid
     */
    public function fetchManualCollections(): array
    {
        $query = <<<'GQL'
        query($cursor: String) {
          collections(first: 250, after: $cursor) {
            pageInfo { hasNextPage endCursor }
            nodes { id title ruleSet { appliedDisjunctively } }
          }
        }
        GQL;
        $map = [];
        $cursor = null;
        do {
            $data = $this->graphql($query, ['cursor' => $cursor]);
            $conn = $data['collections'] ?? ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]];
            foreach ($conn['nodes'] as $node) {
                if (($node['ruleSet'] ?? null) === null) {
                    $map[mb_strtolower(trim($node['title']))] = $node['id'];
                }
            }
            $cursor = $conn['pageInfo']['endCursor'] ?? null;
        } while ((bool) ($conn['pageInfo']['hasNextPage'] ?? false));

        return $map;
    }

    /**
     * Uzupełnia istniejący produkt: kategoria Shopify, typ, tagi do dodania, kolekcje ręczne.
     */
    public function updateProductDetails(string $productId, ?string $categoryId, ?string $productType, array $collectionIds = []): void
    {
        $this->guardWrites();
        $input = array_filter([
            'id' => $productId,
            'category' => $categoryId,
            'productType' => $productType,
            'collectionsToJoin' => $collectionIds ?: null,
        ], fn ($v) => $v !== null);

        $mutation = <<<'GQL'
        mutation($input: ProductInput!) {
          productUpdate(input: $input) {
            product { id }
            userErrors { field message }
          }
        }
        GQL;
        $data = $this->graphql($mutation, ['input' => $input]);
        $errors = $data['productUpdate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    /** gid pozycji magazynowej wariantu (potrzebny do zmiany stanu). */
    public function variantInventoryItemId(string $variantId): ?string
    {
        $data = $this->graphql('query($id: ID!) { productVariant(id: $id) { inventoryItem { id } } }', ['id' => $variantId]);

        return $data['productVariant']['inventoryItem']['id'] ?? null;
    }

    /** Ustawia wagę wariantu (kg). */
    public function updateVariantWeight(string $productId, string $variantId, float $weightKg): void
    {
        $this->guardWrites();
        $mutation = <<<'GQL'
        mutation($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
          productVariantsBulkUpdate(productId: $productId, variants: $variants) {
            userErrors { field message }
          }
        }
        GQL;
        $data = $this->graphql($mutation, ['productId' => $productId, 'variants' => [[
            'id' => $variantId,
            'inventoryItem' => ['measurement' => ['weight' => ['value' => round($weightKg, 3), 'unit' => 'KILOGRAMS']]],
        ]]]);
        $errors = $data['productVariantsBulkUpdate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (waga): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * Tworzy zamówienie z innego kanału sprzedaży (np. Allegro). Klient nie dostaje żadnego e-maila,
     * a stan magazynowy jest pomniejszany.
     *
     * @param array<string, mixed> $order  OrderCreateOrderInput
     * @return array{id: string, name: string}
     *
     * @throws ShopifyUserErrors gdy Shopify odrzuciło dane (zamówienie nie powstało)
     */
    public function createOrder(array $order): array
    {
        $this->guardWrites();

        $data = $this->graphql(<<<'GQL'
        mutation($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
          orderCreate(order: $order, options: $options) {
            order { id name }
            userErrors { field message }
          }
        }
        GQL, ['order' => $order, 'options' => [
            'inventoryBehaviour' => 'DECREMENT_IGNORING_POLICY', 'sendReceipt' => false, 'sendFulfillmentReceipt' => false,
        ]]);

        $errors = $data['orderCreate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new ShopifyUserErrors('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
        $created = $data['orderCreate']['order'] ?? null;
        if ($created === null) {
            throw new RuntimeException('Shopify nie zwróciło utworzonego zamówienia.');
        }

        return ['id' => $created['id'], 'name' => $created['name'] ?? ''];
    }

    /** Czy aplikacja ma dane uprawnienie (np. write_orders). Po dodaniu uprawnienia potrzebny jest nowy token. */
    public function hasScope(string $scope): bool
    {
        $check = function () use ($scope): bool {
            $data = $this->graphql('query { currentAppInstallation { accessScopes { handle } } }');

            return in_array($scope, array_column($data['currentAppInstallation']['accessScopes'] ?? [], 'handle'), true);
        };
        if ($check()) {
            return true;
        }
        if (! $this->tokens->canRefresh()) {
            return false;
        }
        $this->tokens->refresh();

        return $check();
    }

    /** Zmienia status produktu (ACTIVE / DRAFT / ARCHIVED). */
    public function setProductStatus(string $productId, string $status): array
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($input: ProductInput!) {
          productUpdate(input: $input) {
            product { id status }
            userErrors { field message }
          }
        }
        GQL;

        $data = $this->graphql($mutation, [
            'input' => ['id' => $productId, 'status' => strtoupper($status)],
        ]);

        $errors = $data['productUpdate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
    }

    /** Usuwa produkt ze sklepu (nieodwracalne). */
    public function deleteProduct(string $productId): array
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($input: ProductDeleteInput!) {
          productDelete(input: $input) {
            deletedProductId
            userErrors { field message }
          }
        }
        GQL;

        $data = $this->graphql($mutation, ['input' => ['id' => $productId]]);

        $errors = $data['productDelete']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
    }

    /**
     * Zostawia tylko URL-e wyglądające na obrazki (Shopify odrzuca inne pliki).
     * Chroni przed błędem "file type is not supported", który wywalał cały produkt.
     *
     * @param array<int, string> $urls
     * @return array<int, string>
     */
    /**
     * Pobiera dostępne publikacje (kanały sprzedaży) — mapa nazwa => id.
     * Cache w pamięci na czas przebiegu.
     *
     * @return array<string, string>
     */
    private ?array $publicationCache = null;

    /**
     * Zwraca ID publikacji dla nazw kanałów z ustawień (dopasowanie po nazwie,
     * odporne na drobne różnice). Pusta lista nazw = wszystkie kanały.
     *
     * @param array<int, string> $channelNames
     * @return array<int, string>
     */
    public function resolvePublicationIds(array $channelNames): array
    {
        $all = $this->fetchPublications(); // nazwa => id
        if ($channelNames === []) {
            return array_values($all);
        }

        $ids = [];
        foreach ($channelNames as $wanted) {
            $wantedNorm = mb_strtolower(trim($wanted));
            foreach ($all as $name => $id) {
                if (mb_strtolower(trim($name)) === $wantedNorm) {
                    $ids[] = $id;
                    break;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public function fetchPublications(): array
    {
        if ($this->publicationCache !== null) {
            return $this->publicationCache;
        }

        $query = <<<'GQL'
        query {
          publications(first: 50) {
            nodes { id name }
          }
        }
        GQL;

        $map = [];
        try {
            $data = $this->graphql($query);
            foreach ($data['publications']['nodes'] ?? [] as $node) {
                $map[$node['name']] = $node['id'];
            }
        } catch (Throwable) {
            // brak uprawnień read_publications — zwróci pustą mapę
        }

        return $this->publicationCache = $map;
    }

    /**
     * Publikuje produkt na wskazanych kanałach (publikacjach).
     * Domyślnie na wszystkich dostępnych.
     *
     * @param array<int, string>|null $publicationIds  null = wszystkie kanały
     */
    public function publishProduct(string $productId, ?array $publicationIds = null): void
    {
        $this->guardWrites();

        if ($publicationIds === null) {
            $publicationIds = array_values($this->fetchPublications());
        }
        if ($publicationIds === []) {
            return; // brak kanałów — nic do publikowania
        }

        $mutation = <<<'GQL'
        mutation($id: ID!, $input: [PublicationInput!]!) {
          publishablePublish(id: $id, input: $input) {
            userErrors { field message }
          }
        }
        GQL;

        $input = array_map(static fn ($pid) => ['publicationId' => $pid], $publicationIds);

        $data = $this->graphql($mutation, ['id' => $productId, 'input' => $input]);
        $errors = $data['publishablePublish']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (publish): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    private function filterImageUrls(array $urls): array
    {
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic', 'tiff'];

        return array_values(array_filter($urls, static function ($url) use ($allowed) {
            $url = (string) $url;
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                return false;
            }
            // wyłuskaj ścieżkę bez parametrów zapytania i sprawdź rozszerzenie
            $path = parse_url($url, PHP_URL_PATH) ?: $url;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            return in_array($ext, $allowed, true);
        }));
    }

    /**
     * Zapisuje ukryte oznaczenie dostawcy na produkcie (metapole nelhome.supplier).
     * Klient sklepu go nie widzi; służy do rozróżniania produktów różnych dostawców.
     */
    public function setProductSupplier(string $productId, string $supplier): void
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($metafields: [MetafieldsSetInput!]!) {
          metafieldsSet(metafields: $metafields) {
            userErrors { field message }
          }
        }
        GQL;

        $data = $this->graphql($mutation, ['metafields' => [[
            'ownerId' => $productId,
            'namespace' => self::SUPPLIER_NAMESPACE,
            'key' => self::SUPPLIER_KEY,
            'type' => 'single_line_text_field',
            'value' => self::normalizeSupplier($supplier),
        ]]]);

        $errors = $data['metafieldsSet']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors (dostawca): '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function normalizeSupplier(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return $value === '' ? null : $value;
    }

    private function guardWrites(): void
    {
        if (! $this->writesEnabled()) {
            throw new RuntimeException(
                'Zapisy do Shopify są ZABLOKOWANE (SHOPIFY_ENABLE_WRITES=false). '
                .'To jest tryb dry-run — najpierw sprawdź raport, potem włącz zapisy.'
            );
        }
    }
}
