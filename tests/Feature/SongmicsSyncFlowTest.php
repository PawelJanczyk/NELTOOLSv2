<?php

namespace Tests\Feature;

use App\Models\SyncProduct;
use App\Models\SyncRun;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SongmicsSyncFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    private function makeCsv(): string
    {
        $rows = [
            // existing — jest w Shopify (EXIST1), stock się różni (CSV 10 vs Shopify 3)
            ',EXIST1,EXIST1,6955880000001,SONGMICS,Regały,"Regał A","Opis",100.00,,,10,0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,10,0',
            // new — nie ma w Shopify, stock > 0
            ',NEW1,NEW1,6955880000002,VASAGLE,Stoliki,"Stolik B","Opis",50.00,,,7,0,https://x,https://img/2.jpg,,,,,,,,,,,,,,FBM,7,0',
            // possible_match — EAN pasuje do EXIST2, ale SKU inne
            ',DIFF-SKU,DIFF-SKU,6955880000003,SONGMICS,Krzesła,"Krzesło C","Opis",80.00,,,4,0,https://x,https://img/3.jpg,,,,,,,,,,,,,,FBM,4,0',
            // no_stock — nowy, stock 0
            ',ZERO1,ZERO1,6955880000004,SONGMICS,Hantle,"Hantle D","Opis",30.00,,,0,0,https://x,https://img/4.jpg,,,,,,,,,,,,,,FBM,0,0',
        ];
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "\xEF\xBB\xBF".self::HEADER."\n".implode("\n", $rows));

        return $path;
    }

    private function fakeShopify(): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.enable_writes' => false,
        ]);

        Http::fake([
            'test.myshopify.com/*' => Http::response(['data' => ['productVariants' => [
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                'nodes' => [
                    [
                        'id' => 'gid://shopify/ProductVariant/1',
                        'sku' => 'EXIST1', 'barcode' => '6955880000001',
                        'price' => '129.99', 'compareAtPrice' => null,
                        'inventoryQuantity' => 3, 'title' => 'Default',
                        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1'],
                        'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'Regał A', 'status' => 'ACTIVE', 'handle' => 'regal-a'],
                    ],
                    [
                        'id' => 'gid://shopify/ProductVariant/2',
                        'sku' => 'EXIST2', 'barcode' => '6955880000003',
                        'price' => '99.99', 'compareAtPrice' => null,
                        'inventoryQuantity' => 5, 'title' => 'Default',
                        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/2'],
                        'product' => ['id' => 'gid://shopify/Product/2', 'title' => 'Krzesło C stare', 'status' => 'ACTIVE', 'handle' => 'krzeslo-c'],
                    ],
                    [
                        'id' => 'gid://shopify/ProductVariant/3',
                        'sku' => 'GONE1', 'barcode' => '6955880000099',
                        'price' => '199.99', 'compareAtPrice' => null,
                        'inventoryQuantity' => 8, 'title' => 'Default',
                        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/3'],
                        'product' => ['id' => 'gid://shopify/Product/3', 'title' => 'Produkt wycofany', 'status' => 'ACTIVE', 'handle' => 'wycofany', 'supplier' => ['value' => 'songmics']],
                    ],
                    [
                        // Produkt spoza Songmics (np. inny dostawca) — brak w pliku, ale NIE wolno go ruszać.
                        'id' => 'gid://shopify/ProductVariant/4',
                        'sku' => 'OTHER1', 'barcode' => null,
                        'price' => '69.00', 'compareAtPrice' => null,
                        'inventoryQuantity' => 4, 'title' => 'Default',
                        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/4'],
                        'product' => ['id' => 'gid://shopify/Product/4', 'title' => 'Pudełko na zegarki', 'status' => 'ACTIVE', 'handle' => 'pudelko', 'supplier' => null],
                    ],
                    [
                        'id' => 'gid://shopify/ProductVariant/5',
                        'sku' => 'DXL-1', 'barcode' => null,
                        'price' => '299.00', 'compareAtPrice' => null,
                        'inventoryQuantity' => 2, 'title' => 'Default',
                        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/5'],
                        'product' => ['id' => 'gid://shopify/Product/5', 'title' => 'Produkt DropXL', 'status' => 'ACTIVE', 'handle' => 'dxl', 'supplier' => ['value' => 'dropxl']],
                    ],
                ],
            ]]], 200),
        ]);
    }

    public function test_full_dry_run_flow(): void
    {
        $this->fakeShopify();
        $csv = $this->makeCsv();

        /** @var SongmicsSyncService $service */
        $service = app(SongmicsSyncService::class);
        $run = $service->syncFromFile($csv, 'test.csv');

        $this->assertSame('completed', $run->status);
        $this->assertTrue($run->dry_run);
        $this->assertSame(4, $run->csv_total);
        $this->assertSame(1, $run->count_new);
        $this->assertSame(1, $run->count_existing);
        $this->assertSame(1, $run->count_possible_match);
        $this->assertSame(1, $run->count_no_stock);
        $this->assertSame(1, $run->count_missing_from_csv);
        $this->assertSame(0, $run->count_errors);

        // existing: stock do aktualizacji 3→10, cena wyliczona z 100 zł: 82 × 1.3 = 106.60
        $exist = SyncProduct::where('sku', 'EXIST1')->first();
        $this->assertSame('update_stock', $exist->action);
        $this->assertSame(3, $exist->shopify_stock_before);
        $this->assertSame(10, $exist->shopify_stock_after);
        $this->assertSame(106.60, $exist->shop_price);
        $this->assertFalse($exist->executed); // dry-run!

        // possible_match wymaga decyzji
        $diff = SyncProduct::where('sku', 'DIFF-SKU')->first();
        $this->assertSame('needs_decision', $diff->action);
        $this->assertSame('ean', $diff->match_method);

        // zniknięty z CSV → stock 0 + draft (w dry-run tylko zaplanowane)
        $gone = SyncProduct::where('sku', 'GONE1')->first();
        $this->assertSame('missing_from_csv', $gone->comparison_status);
        $this->assertSame('zero+draft', $gone->action);
        $this->assertSame(0, $gone->shopify_stock_after);
        $this->assertFalse($gone->executed);

        // Produkty bez oznaczenia Songmics (inny dostawca / bez oznaczenia) nie są ruszane
        $this->assertNull(SyncProduct::where('sku', 'OTHER1')->first());
        $this->assertNull(SyncProduct::where('sku', 'DXL-1')->first());

        // W dry-run NIE wolno wysłać żadnej mutacji do Shopify
        Http::assertNotSent(fn ($request) => str_contains($request->body(), 'mutation'));
    }

    public function test_writes_blocked_when_flag_off(): void
    {
        $this->fakeShopify();

        $this->expectExceptionMessage('ZABLOKOWANE');
        app(\App\Services\ShopifyClient::class)->setInventoryQuantity('gid://shopify/InventoryItem/1', 5);
    }
}
