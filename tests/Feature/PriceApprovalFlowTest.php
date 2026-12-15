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

    public function test_large_price_increase_applies_and_is_reported(): void
    {
        // Cena rośnie mocno (Shopify 50 → nowa wyższa). Ma wejść AUTOMATYCZNIE + trafić do raportu.
        $this->fakeShopifyWithVariant(50.00);
        SyncSetting::current()->update([
            'price_mode_existing' => 'update',
            'price_report_threshold' => 25,
            'update_stock_existing' => true,
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csvWithPrice('PROD1', 100.00, 8), 'test.csv');

        // cena WYSŁANA automatycznie (ochrona marży)
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'productVariantsBulkUpdate'));
        // duża zmiana → wpis raportowy (status 'reported', nie 'pending')
        $this->assertSame(1, PriceApproval::where('status', 'reported')->count());
        $this->assertSame(0, PriceApproval::where('status', 'pending')->count());
    }

    public function test_small_price_change_applies_automatically(): void
    {
        // Mała zmiana → automat, bez raportu
        $this->fakeShopifyWithVariant(105.00);
        SyncSetting::current()->update([
            'price_mode_existing' => 'update',
            'price_report_threshold' => 25,
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csvWithPrice('PROD1', 100.00, 8), 'test.csv');

        $this->assertSame(0, PriceApproval::where('status', 'reported')->count());
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'productVariantsBulkUpdate'));
    }
}
