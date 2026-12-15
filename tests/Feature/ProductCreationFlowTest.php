<?php

namespace Tests\Feature;

use App\Models\SyncProduct;
use App\Models\SyncSetting;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductCreationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    private function makeCsv(int $newCount = 3): string
    {
        $rows = [];
        for ($i = 1; $i <= $newCount; $i++) {
            $rows[] = ",NEW{$i},NEW{$i},69558800000{$i}0,SONGMICS,Regały,\"Regał numer {$i}\",\"Opis produktu {$i}\",100.00,,,5,0,https://x,https://img/{$i}.jpg,,,,,,,,,,,,,,FBM,5,0";
        }
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "\xEF\xBB\xBF".self::HEADER."\n".implode("\n", $rows));

        return $path;
    }

    private function enableLiveShopify(): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);

        Http::fake([
            'test.myshopify.com/*' => function ($request) {
                $body = $request->data();
                $query = $body['query'] ?? '';

                // Zapytanie o warianty (puste — brak istniejących produktów)
                if (str_contains($query, 'productVariants')) {
                    return Http::response(['data' => ['productVariants' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [],
                    ]]], 200);
                }

                // Mutacja tworzenia produktu
                if (str_contains($query, 'productSet')) {
                    return Http::response(['data' => ['productSet' => [
                        'product' => [
                            'id' => 'gid://shopify/Product/999',
                            'handle' => 'regal-testowy',
                            'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/999']]],
                        ],
                        'userErrors' => [],
                    ]]], 200);
                }

                return Http::response(['data' => []], 200);
            },
        ]);
    }

    public function test_live_creates_products_as_draft(): void
    {
        $this->enableLiveShopify();
        SyncSetting::current()->update(['add_new_products' => true, 'new_product_status' => 'draft']);

        $run = app(SongmicsSyncService::class)->syncFromFile($this->makeCsv(3), 'test.csv');

        $this->assertFalse($run->dry_run);
        $this->assertSame(3, $run->count_created);
        $this->assertSame(0, $run->count_errors);

        // wszystkie utworzone i wykonane
        $created = SyncProduct::where('action', 'create_draft')->get();
        $this->assertCount(3, $created);
        $this->assertTrue($created->every(fn ($p) => $p->executed));

        // sprawdź, że mutacja tworzenia zawierała status DRAFT i markę NELHOME.pl
        Http::assertSent(function ($request) {
            $body = $request->data();
            $vars = $body['variables'] ?? [];
            if (! isset($vars['input']['status'])) {
                return false;
            }

            return $vars['input']['status'] === 'DRAFT'
                && str_contains($vars['input']['descriptionHtml'] ?? '', 'NELHOME.pl to gwarancja');
        });

        // nowy produkt dostaje ukryte oznaczenie dostawcy Songmics
        Http::assertSent(function ($request) {
            $mf = $request->data()['variables']['input']['metafields'][0] ?? null;

            return $mf !== null
                && $mf['namespace'] === 'nelhome'
                && $mf['key'] === 'supplier'
                && $mf['value'] === 'songmics';
        });
    }

    public function test_existing_unmarked_product_gets_supplier_mark_once(): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);
        SyncSetting::current()->update(['add_new_products' => false]);

        $csv = $this->makeCsv(1);
        $sku = app(\App\Services\SongmicsCsvParser::class)->parseFile($csv)['products'][0]['sku'];

        Http::fake([
            'test.myshopify.com/*' => function ($request) use ($sku) {
                $query = $request->data()['query'] ?? '';
                if (str_contains($query, 'productVariants(')) {
                    return Http::response(['data' => ['productVariants' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [[
                            'id' => 'gid://shopify/ProductVariant/7', 'sku' => $sku, 'barcode' => null,
                            'price' => '100.00', 'compareAtPrice' => null, 'inventoryQuantity' => 1, 'title' => 'Default',
                            'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/7'],
                            'product' => ['id' => 'gid://shopify/Product/7', 'title' => 'Stary produkt', 'status' => 'ACTIVE', 'handle' => 'stary', 'supplier' => null],
                        ]],
                    ]]], 200);
                }

                return Http::response(['data' => [
                    'metafieldsSet' => ['userErrors' => []],
                    'inventorySetQuantities' => ['userErrors' => []],
                    'productVariantsBulkUpdate' => ['userErrors' => []],
                ]], 200);
            },
        ]);

        app(SongmicsSyncService::class)->syncFromFile($csv, 'test.csv');

        $marks = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->data()['query'] ?? '', 'metafieldsSet'));
        $this->assertCount(1, $marks);
        $mf = $marks->first()[0]->data()['variables']['metafields'][0];
        $this->assertSame('gid://shopify/Product/7', $mf['ownerId']);
        $this->assertSame('songmics', $mf['value']);
    }

    public function test_limit_caps_creation_per_run(): void
    {
        $this->enableLiveShopify();
        SyncSetting::current()->update([
            'add_new_products' => true,
            'new_product_status' => 'draft',
            'max_new_products_per_run' => 2,
        ]);

        $run = app(SongmicsSyncService::class)->syncFromFile($this->makeCsv(5), 'test.csv');

        // tylko 2 utworzone mimo 5 nowych
        $this->assertSame(2, $run->count_created);
        $this->assertSame(3, SyncProduct::where('action', 'create_pending')->count());
    }
}
