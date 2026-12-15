<?php

namespace Tests\Unit;

use App\Services\ProductMatcher;
use PHPUnit\Framework\TestCase;

class ProductMatcherTest extends TestCase
{
    private ProductMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new ProductMatcher();
    }

    private function csvProduct(array $overrides = []): array
    {
        return array_merge([
            'sku' => 'ABC123',
            'origin_sku' => 'ABC123',
            'ean' => '6955880000001',
            'title' => 'Produkt testowy',
            'price' => 100.0,
            'stock' => 5,
            'images' => ['https://img/1.jpg'],
            'validation_errors' => [],
        ], $overrides);
    }

    private function shopifyVariant(array $overrides = []): array
    {
        return array_merge([
            'product_id' => 'gid://shopify/Product/1',
            'variant_id' => 'gid://shopify/ProductVariant/11',
            'inventory_item_id' => 'gid://shopify/InventoryItem/111',
            'sku' => 'ABC123',
            'barcode' => '6955880000001',
            'price' => 120.0,
            'inventory_quantity' => 3,
            'status' => 'ACTIVE',
        ], $overrides);
    }

    public function test_match_by_sku_gives_existing(): void
    {
        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant()]);

        $this->assertSame('existing', $result['matched'][0]['comparison_status']);
        $this->assertSame('sku', $result['matched'][0]['match_method']);
        $this->assertSame([], $result['missing_from_csv']);
    }

    public function test_match_by_origin_sku_when_sku_differs(): void
    {
        $csv = $this->csvProduct(['sku' => 'NEW-CODE', 'origin_sku' => 'OLD-CODE', 'ean' => null]);
        $shop = $this->shopifyVariant(['sku' => 'OLD-CODE', 'barcode' => null]);

        $result = $this->matcher->match([$csv], [$shop]);

        $this->assertSame('existing', $result['matched'][0]['comparison_status']);
        $this->assertSame('origin_sku', $result['matched'][0]['match_method']);
    }

    public function test_ean_only_match_is_possible_match(): void
    {
        $csv = $this->csvProduct(['sku' => 'CSV-SKU', 'origin_sku' => 'CSV-SKU']);
        $shop = $this->shopifyVariant(['sku' => 'INNY-SKU']);

        $result = $this->matcher->match([$csv], [$shop]);

        $this->assertSame('possible_match', $result['matched'][0]['comparison_status']);
        $this->assertSame('ean', $result['matched'][0]['match_method']);
    }

    public function test_unmatched_with_stock_is_new(): void
    {
        $csv = $this->csvProduct(['sku' => 'BRAND-NEW', 'origin_sku' => 'BRAND-NEW', 'ean' => '9999999999999']);

        $result = $this->matcher->match([$csv], [$this->shopifyVariant()]);

        $this->assertSame('new', $result['matched'][0]['comparison_status']);
        $this->assertNull($result['matched'][0]['match_method']);
    }

    public function test_unmatched_with_zero_stock_is_no_stock(): void
    {
        $csv = $this->csvProduct(['sku' => 'ZERO', 'origin_sku' => 'ZERO', 'ean' => null, 'stock' => 0]);

        $result = $this->matcher->match([$csv], []);

        $this->assertSame('no_stock', $result['matched'][0]['comparison_status']);
    }

    public function test_invalid_takes_precedence(): void
    {
        $csv = $this->csvProduct(['validation_errors' => ['Brak zdjęć']]);

        $result = $this->matcher->match([$csv], [$this->shopifyVariant()]);

        $this->assertSame('invalid', $result['matched'][0]['comparison_status']);
    }

    public function test_sku_matching_is_case_insensitive_and_trimmed(): void
    {
        $csv = $this->csvProduct(['sku' => '  abc123 ', 'ean' => null]);

        $result = $this->matcher->match([$csv], [$this->shopifyVariant(['barcode' => null])]);

        $this->assertSame('existing', $result['matched'][0]['comparison_status']);
    }

    public function test_shopify_product_absent_from_csv_is_missing(): void
    {
        $shopOnly = $this->shopifyVariant(['sku' => 'TYLKO-W-SHOPIFY', 'barcode' => '1111111111111']);

        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant(), $shopOnly]);

        $this->assertCount(1, $result['missing_from_csv']);
        $this->assertSame('TYLKO-W-SHOPIFY', $result['missing_from_csv'][0]['sku']);
    }

    public function test_shopify_variant_without_sku_is_ignored_in_missing(): void
    {
        $noSku = $this->shopifyVariant(['sku' => null, 'barcode' => null]);

        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant(), $noSku]);

        $this->assertSame([], $result['missing_from_csv']);
    }

    public function test_excluded_vendor_variants_are_ignored(): void
    {
        // vidaXL nie jest w CSV — bez wykluczenia trafiłby do missing_from_csv.
        $vidaxl = $this->shopifyVariant(['sku' => 'VIDA-1', 'barcode' => null, 'vendor' => 'vidaXL']);
        $songmics = $this->shopifyVariant(['sku' => 'ABC123', 'vendor' => 'NELHOME.pl']);

        $result = $this->matcher->match([$this->csvProduct()], [$songmics, $vidaxl], ['vidaxl']);

        // vidaXL nie może pojawić się jako "zniknięty"
        $this->assertSame([], $result['missing_from_csv']);
        $this->assertSame(1, $result['excluded_count']);
        // produkt Songmics nadal dopasowany normalnie
        $this->assertSame('existing', $result['matched'][0]['comparison_status']);
    }

    public function test_vendor_exclusion_is_case_insensitive(): void
    {
        $v1 = $this->shopifyVariant(['sku' => 'V1', 'barcode' => null, 'vendor' => 'VIDAXL']);
        $v2 = $this->shopifyVariant(['sku' => 'V2', 'barcode' => null, 'vendor' => 'VidaXL']);
        $v3 = $this->shopifyVariant(['sku' => 'V3', 'barcode' => null, 'vendor' => 'vidaxl ']);

        $result = $this->matcher->match([$this->csvProduct(['sku' => 'X', 'origin_sku' => 'X', 'ean' => null])], [$v1, $v2, $v3], ['vidaxl']);

        $this->assertSame(3, $result['excluded_count']);
        $this->assertSame([], $result['missing_from_csv']);
    }

    public function test_no_exclusion_when_list_empty(): void
    {
        $vidaxl = $this->shopifyVariant(['sku' => 'VIDA-1', 'barcode' => null, 'vendor' => 'vidaXL']);

        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant(), $vidaxl], []);

        // bez listy wykluczeń vidaXL trafia do missing (stare zachowanie)
        $this->assertSame(0, $result['excluded_count']);
        $this->assertCount(1, $result['missing_from_csv']);
    }

    public function test_only_supplier_limits_missing_to_marked_products(): void
    {
        $songmicsGone = $this->shopifyVariant(['sku' => 'GONE', 'barcode' => null, 'supplier' => 'songmics']);
        $unmarked = $this->shopifyVariant(['sku' => 'OWN-1', 'barcode' => null, 'supplier' => null]);
        $dropxl = $this->shopifyVariant(['sku' => 'DXL-1', 'barcode' => null, 'supplier' => 'dropxl']);

        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant(), $songmicsGone, $unmarked, $dropxl], [], 'songmics');

        $this->assertCount(1, $result['missing_from_csv']);
        $this->assertSame('GONE', $result['missing_from_csv'][0]['sku']);
        $this->assertSame(2, $result['skipped_other_supplier']);
    }

    public function test_only_supplier_does_not_affect_matching_of_unmarked_products(): void
    {
        // Produkt Songmics bez oznaczenia (sprzed zmiany) nadal jest dopasowywany i aktualizowany.
        $result = $this->matcher->match([$this->csvProduct()], [$this->shopifyVariant(['supplier' => null])], [], 'songmics');

        $this->assertSame('existing', $result['matched'][0]['comparison_status']);
    }
}
