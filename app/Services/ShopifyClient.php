<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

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
              product { id title status handle }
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
        if (! $locationId) {
            throw new RuntimeException('Brak SHOPIFY_LOCATION_ID w konfiguracji.');
        }

        $data = $this->graphql($mutation, [
            'input' => [
                'name' => 'available',
                'reason' => 'correction',
                'ignoreCompareQuantity' => true,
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
            /** @var Response $response */
            $response = Http::withHeaders([
                'X-Shopify-Access-Token' => config('neltools.shopify.admin_access_token'),
                'Content-Type' => 'application/json',
            ])->timeout(60)->post($url, ['query' => $query, 'variables' => $variables]);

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
