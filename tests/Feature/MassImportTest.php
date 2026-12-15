<?php

namespace Tests\Feature;

use App\Models\ImportQueue;
use App\Models\SyncSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MassImportTest extends TestCase
{
    use RefreshDatabase;

    private function fakeShopifyCreate(): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
            'neltools.openai.api_key' => '', // AI off, żeby test był deterministyczny
        ]);

        Http::fake([
            'test.myshopify.com/*' => function ($request) {
                $q = $request->data()['query'] ?? '';
                if (str_contains($q, 'productSet')) {
                    return Http::response(['data' => ['productSet' => [
                        'product' => [
                            'id' => 'gid://shopify/Product/'.rand(1000, 9999),
                            'handle' => 'p', 'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/1']]],
                        ],
                        'userErrors' => [],
                    ]]], 200);
                }
                if (str_contains($q, 'collections')) {
                    return Http::response(['data' => ['collections' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []]]], 200);
                }
                if (str_contains($q, 'publications')) {
                    return Http::response(['data' => ['publications' => ['nodes' => []]]], 200);
                }
                if (str_contains($q, 'publishablePublish')) {
                    return Http::response(['data' => ['publishablePublish' => ['userErrors' => []]]], 200);
                }

                return Http::response(['data' => []], 200);
            },
        ]);
    }

    private function queueProduct(string $sku, int $stock = 5): void
    {
        ImportQueue::create([
            'sku' => $sku,
            'status' => 'pending',
            'product_data' => [
                'sku' => $sku, 'title' => "Produkt {$sku}", 'description' => 'Opis',
                'price' => 100.0, 'stock' => $stock, 'ean' => '1234567890123',
                'category' => 'Regały', 'images' => ['https://img/1.jpg'],
                'comparison_status' => 'new',
            ],
        ]);
    }

    public function test_batch_processes_limited_number(): void
    {
        $this->fakeShopifyCreate();
        SyncSetting::current()->update(['create_collections' => false, 'auto_taxonomy' => false]);

        for ($i = 1; $i <= 5; $i++) {
            $this->queueProduct("SKU{$i}");
        }

        $this->artisan('songmics:mass-import --batch=3')->assertSuccessful();

        $this->assertSame(3, ImportQueue::where('status', 'done')->count());
        $this->assertSame(2, ImportQueue::where('status', 'pending')->count());
    }

    public function test_resume_continues_from_where_left_off(): void
    {
        $this->fakeShopifyCreate();
        SyncSetting::current()->update(['create_collections' => false, 'auto_taxonomy' => false]);

        for ($i = 1; $i <= 5; $i++) {
            $this->queueProduct("SKU{$i}");
        }

        // pierwsza partia
        $this->artisan('songmics:mass-import --batch=3')->assertSuccessful();
        // druga partia (wznowienie) — przetworzy pozostałe 2
        $this->artisan('songmics:mass-import --batch=3')->assertSuccessful();

        $this->assertSame(5, ImportQueue::where('status', 'done')->count());
        $this->assertSame(0, ImportQueue::where('status', 'pending')->count());
    }

    public function test_writes_disabled_blocks_import(): void
    {
        config(['neltools.shopify.enable_writes' => false]);
        $this->queueProduct('SKU1');

        $this->artisan('songmics:mass-import --batch=10')->assertFailed();
        $this->assertSame(1, ImportQueue::where('status', 'pending')->count());
    }

    public function test_retry_failed_resets_status(): void
    {
        ImportQueue::create(['sku' => 'X', 'status' => 'failed', 'product_data' => ['sku' => 'X'], 'error_message' => 'boom']);

        $this->artisan('songmics:mass-import --retry-failed')->assertSuccessful();
        $this->assertSame('pending', ImportQueue::first()->status);
    }
}
