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
    public function isConfigured(): bool
    {
        return (bool) config('neltools.shopify.shop_domain')
            && (bool) config('neltools.shopify.admin_access_token');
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
              product { id title status handle vendor }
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
    public function setInventoryQuantity(string $inventoryItemId, int $quantity): array
    {
        $this->guardWrites();

        $mutation = <<<'GQL'
        mutation($input: InventorySetQuantitiesInput!) {
          inventorySetQuantities(input: $input) {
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

        $data = $this->graphql($mutation, [
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'quantities' => [[
                    'inventoryItemId' => $inventoryItemId,
                    'locationId' => $locationId,
                    'quantity' => $quantity,
                ]],
            ],
        ]);

        $errors = $data['inventorySetQuantities']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
    }

    /** Aktualizacja ceny wariantu. */
    public function updateVariantPrice(string $productId, string $variantId, float $price, ?float $compareAtPrice = null): array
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
        if ($compareAtPrice !== null) {
            $variant['compareAtPrice'] = number_format($compareAtPrice, 2, '.', '');
        }

        $data = $this->graphql($mutation, ['productId' => $productId, 'variants' => [$variant]]);

        $errors = $data['productVariantsBulkUpdate']['userErrors'] ?? [];
        if ($errors !== []) {
            throw new RuntimeException('Shopify userErrors: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
        }

        return $data;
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

        $attempts = 0;
        do {
            $attempts++;
            $payload = ['query' => $query];
            if ($variables !== []) {
                $payload['variables'] = $variables;
            }

            /** @var Response $response */
            $response = Http::withHeaders([
                'X-Shopify-Access-Token' => config('neltools.shopify.admin_access_token'),
                'Content-Type' => 'application/json',
            ])->timeout(60)->post($url, $payload);

            if ($response->status() === 429 && $attempts < 5) {
                sleep((int) ($response->header('Retry-After') ?: 2));
                continue;
            }

            break;
        } while (true);

        if ($response->failed()) {
            throw new RuntimeException("Shopify HTTP {$response->status()}: ".mb_substr($response->body(), 0, 500));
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
                'inventoryItem' => ['tracked' => true],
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
            $productInput['files'] = array_map(
                static fn (string $url) => ['originalSource' => $url, 'contentType' => 'IMAGE'],
                array_slice($data['images'], 0, 12),
            );
        }
        if (($data['seo_title'] ?? null) || ($data['seo_description'] ?? null)) {
            $productInput['seo'] = array_filter([
                'title' => $data['seo_title'] ?? null,
                'description' => $data['seo_description'] ?? null,
            ]);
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
    public function suggestTaxonomyCategory(string $query): ?string
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        $gql = <<<'GQL'
        query($search: String!) {
          taxonomy {
            categories(search: $search, first: 1) {
              nodes { id name }
            }
          }
        }
        GQL;

        try {
            $data = $this->graphql($gql, ['search' => $query]);
            $node = $data['taxonomy']['categories']['nodes'][0] ?? null;

            return $node['id'] ?? null;
        } catch (Throwable) {
            return null; // brak taksonomii nie może blokować tworzenia produktu
        }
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
