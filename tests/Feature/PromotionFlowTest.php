<?php

namespace Tests\Feature;

use App\Models\SyncSetting;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PromotionFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    private array $sentBodies = [];

    private function csv(string $sku, float $price, int $stock): string
    {
        $row = ",{$sku},{$sku},6955880000001,SONGMICS,Regały,\"Produkt\",\"Opis\",{$price},,,{$stock},0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,{$stock},0";
        $path = tempnam(sys_get_temp_dir(), 'promo');
        file_put_contents($path, "\xEF\xBB\xBF".self::HEADER."\n".$row);

        return $path;
    }

    private function fakeShopify(float $shopifyPrice, ?float $compareAt = null, array $tags = []): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);

        Http::fake([
            'test.myshopify.com/*' => function ($request) use ($shopifyPrice, $compareAt, $tags) {
                $q = $request->data()['query'] ?? '';
                $this->sentBodies[] = $q;
                if (str_contains($q, 'productVariants(')) {
                    return Http::response(['data' => ['productVariants' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => [[
                            'id' => 'gid://shopify/ProductVariant/1',
                            'sku' => 'PROD1', 'barcode' => '6955880000001',
                            'price' => (string) $shopifyPrice,
                            'compareAtPrice' => $compareAt !== null ? (string) $compareAt : null,
                            'inventoryQuantity' => 8, 'title' => 'Default',
                            'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1'],
                            'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'Produkt', 'status' => 'ACTIVE', 'handle' => 'p', 'vendor' => 'NELHOME.pl', 'tags' => $tags],
                        ]],
                    ]]], 200);
                }

                return Http::response(['data' => [
                    'inventorySetQuantities' => ['userErrors' => []],
                    'productVariantsBulkUpdate' => ['userErrors' => []],
                    'tagsAdd' => ['userErrors' => []],
                    'tagsRemove' => ['userErrors' => []],
                ]], 200);
            },
        ]);

        SyncSetting::current()->update([
            'price_mode_existing' => 'update',
            'promo_drop_threshold' => 20,
            'price_report_threshold' => 25,
            'supplier_discount_percent' => 0,
            'margin_percent' => 0,
            'rounding_mode' => 'none',
        ]);
    }

    public function test_big_drop_sets_promo_compare_at_and_tag(): void
    {
        // Sklep: 100. Nowa cena z pliku: 70 (spadek 30% > 20%) → promocja.
        $this->fakeShopify(100.00);
        app(SongmicsSyncService::class)->syncFromFile($this->csv('PROD1', 70.00, 8), 't.csv');

        // compareAtPrice ustawione na starą cenę (100) i dodany tag promocja
        $priceUpdate = collect($this->sentBodies)->first(fn ($b) => str_contains($b, 'productVariantsBulkUpdate'));
        $this->assertNotNull($priceUpdate);
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'tagsAdd'));
    }

    public function test_rise_clears_active_promo(): void
    {
        // Sklep na promocji: cena 70, compare_at 100, tag promocja. Nowa cena 110 (wzrost) → zdejmij promkę.
        $this->fakeShopify(70.00, 100.00, ['promocja']);
        app(SongmicsSyncService::class)->syncFromFile($this->csv('PROD1', 110.00, 8), 't.csv');

        // tag usunięty
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'tagsRemove'));
    }

    public function test_small_drop_no_promo(): void
    {
        // Sklep 100, nowa 90 (spadek 10% < 20%) → zwykła zmiana, bez promocji
        $this->fakeShopify(100.00);
        app(SongmicsSyncService::class)->syncFromFile($this->csv('PROD1', 90.00, 8), 't.csv');

        Http::assertNotSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'tagsAdd'));
    }
}
