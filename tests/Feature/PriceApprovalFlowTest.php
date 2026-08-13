<?php

namespace Tests\Feature;

use App\Models\PriceApproval;
use App\Models\SyncSetting;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PriceApprovalFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    private function csvWithPrice(string $sku, float $price, int $stock): string
    {
        $row = ",{$sku},{$sku},6955880000001,SONGMICS,Regały,\"Produkt\",\"Opis\",{$price},,,{$stock},0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,{$stock},0";
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "\xEF\xBB\xBF".self::HEADER."\n".$row);

        return $path;
    }

    private function fakeShopifyWithVariant(float $shopifyPrice): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);

        Http::fake([
            'test.myshopify.com/*' => function ($request) use ($shopifyPrice) {
                $q = $request->data()['query'] ?? '';
                if (str_contains($q, 'productVariants')) {
                    return Http::response(['data' => ['productVariants' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [[
                            'id' => 'gid://shopify/ProductVariant/1',
                            'sku' => 'PROD1', 'barcode' => '6955880000001',
                            'price' => (string) $shopifyPrice, 'compareAtPrice' => null,
                            'inventoryQuantity' => 5, 'title' => 'Default',
                            'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1'],
                            'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'Produkt', 'status' => 'ACTIVE', 'handle' => 'p', 'vendor' => 'NELHOME.pl'],
                        ]],
                    ]]], 200);
                }

                return Http::response(['data' => ['inventorySetQuantities' => ['userErrors' => []], 'productVariantsBulkUpdate' => ['userErrors' => []]]], 200);
            },
        ]);
    }

    public function test_large_price_change_goes_to_approval_queue(): void
    {
        // CSV cena 100 → sklep: 100×0.82×1.3 = 106.60. Shopify ma 50 → zmiana +113% > 10%
        $this->fakeShopifyWithVariant(50.00);
        SyncSetting::current()->update([
            'price_mode_existing' => 'update',
            'price_change_approval_threshold' => 10,
            'update_stock_existing' => true,
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csvWithPrice('PROD1', 100.00, 8), 'test.csv');

        // cena trafiła do kolejki, NIE została wysłana jako mutacja ceny
        $this->assertSame(1, PriceApproval::where('status', 'pending')->count());
        $approval = PriceApproval::first();
        $this->assertSame('PROD1', $approval->sku);
        $this->assertSame(50.0, $approval->old_price);
        $this->assertSame(106.60, $approval->new_price);

        // stan MA być zaktualizowany mimo wstrzymanej ceny
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'inventorySetQuantities'));
        // cena NIE wysłana automatycznie
        Http::assertNotSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'productVariantsBulkUpdate'));
    }

    public function test_small_price_change_applies_automatically(): void
    {
        // Shopify ma 105 → zmiana do 106.60 = ~1.5% < 10% → automat
        $this->fakeShopifyWithVariant(105.00);
        SyncSetting::current()->update([
            'price_mode_existing' => 'update',
            'price_change_approval_threshold' => 10,
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csvWithPrice('PROD1', 100.00, 8), 'test.csv');

        $this->assertSame(0, PriceApproval::where('status', 'pending')->count());
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'productVariantsBulkUpdate'));
    }
}
