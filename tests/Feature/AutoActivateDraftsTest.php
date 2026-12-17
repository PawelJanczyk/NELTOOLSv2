<?php

namespace Tests\Feature;

use App\Models\SyncProduct;
use App\Models\SyncSetting;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Szkic Songmics z towarem w pliku (stan > 3) wraca sam do sprzedaży:
 * ACTIVE + publikacja w kanałach. Duplikaty EAN i produkty bez zdjęć są pomijane.
 */
class AutoActivateDraftsTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    /** @var array<int, array{query: string, variables: array}> */
    private array $sent = [];

    /** @param array<int, array{0:string,1:string,2:int}> $rows sku, ean, stock */
    private function csv(array $rows): string
    {
        $lines = [];
        foreach ($rows as [$sku, $ean, $stock]) {
            $lines[] = ",{$sku},{$sku},{$ean},SONGMICS,Regały,\"Produkt {$sku}\",\"Opis\",100.00,,,{$stock},0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,{$stock},0";
        }
        $path = tempnam(sys_get_temp_dir(), 'act');
        file_put_contents($path, "\xEF\xBB\xBF".self::HEADER."\n".implode("\n", $lines));

        return $path;
    }

    /** @param array<int, array{sku:string, ean:string, status:string, qty:int, image?:bool}> $products */
    private function fakeShopify(array $products, string $channels = ''): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);

        $nodes = [];
        foreach ($products as $i => $p) {
            $n = $i + 1;
            $nodes[] = [
                'id' => "gid://shopify/ProductVariant/{$n}",
                'sku' => $p['sku'], 'barcode' => $p['ean'],
                'price' => '130.00', 'compareAtPrice' => null,
                'inventoryQuantity' => $p['qty'], 'title' => 'Default',
                'inventoryItem' => ['id' => "gid://shopify/InventoryItem/{$n}"],
                'product' => [
                    'id' => "gid://shopify/Product/{$n}", 'title' => 'Produkt '.$p['sku'], 'status' => $p['status'],
                    'handle' => 'p'.$n, 'vendor' => 'NELHOME.pl', 'tags' => [],
                    'featuredMedia' => ($p['image'] ?? true) ? ['id' => "gid://shopify/MediaImage/{$n}"] : null,
                    'supplier' => ['value' => 'songmics'],
                ],
            ];
        }

        Http::fake([
            'test.myshopify.com/*' => function ($request) use ($nodes) {
                $q = $request->data()['query'] ?? '';
                $this->sent[] = ['query' => $q, 'variables' => $request->data()['variables'] ?? []];
                if (str_contains($q, 'productVariants(')) {
                    return Http::response(['data' => ['productVariants' => [
                        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        'nodes' => $nodes,
                    ]]], 200);
                }
                if (str_contains($q, 'publications(')) {
                    return Http::response(['data' => ['publications' => ['nodes' => [
                        ['id' => 'gid://shopify/Publication/1', 'name' => 'Sklep online'],
                        ['id' => 'gid://shopify/Publication/2', 'name' => 'Google & YouTube'],
                    ]]]], 200);
                }

                return Http::response(['data' => [
                    'inventorySetQuantities' => ['userErrors' => []],
                    'productVariantsBulkUpdate' => ['userErrors' => []],
                    'productUpdate' => ['product' => ['id' => 'x', 'status' => 'ACTIVE'], 'userErrors' => []],
                    'publishablePublish' => ['userErrors' => []],
                    'metafieldsSet' => ['userErrors' => []],
                ]], 200);
            },
        ]);

        SyncSetting::current()->update([
            'supplier_discount_percent' => 0,
            'margin_percent' => 30,
            'rounding_mode' => 'none',
            'sales_channels' => $channels,
            'auto_activate_drafts' => true,
            'auto_activate_above' => 3,
        ]);
    }

    /** @return array<int, string> ID produktów, które dostały status ACTIVE */
    private function activatedIds(): array
    {
        return collect($this->sent)
            ->filter(fn ($s) => str_contains($s['query'], 'productUpdate') && ($s['variables']['input']['status'] ?? null) === 'ACTIVE')
            ->map(fn ($s) => $s['variables']['input']['id'])
            ->values()->all();
    }

    private function publishedIds(): array
    {
        return collect($this->sent)
            ->filter(fn ($s) => str_contains($s['query'], 'publishablePublish'))
            ->map(fn ($s) => $s['variables']['id'])
            ->values()->all();
    }

    public function test_draft_with_stock_above_threshold_is_activated_and_published(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'DRAFT', 'qty' => 0],
        ], 'Sklep online, Google & YouTube');

        app(SongmicsSyncService::class)->syncFromFile($this->csv([['A1', '1000000000001', 12]]), 't.csv');

        $this->assertSame(['gid://shopify/Product/1'], $this->activatedIds());
        $this->assertSame(['gid://shopify/Product/1'], $this->publishedIds());
        $publish = collect($this->sent)->first(fn ($s) => str_contains($s['query'], 'publishablePublish'));
        $this->assertCount(2, $publish['variables']['input']); // oba kanały

        // stan ustawiony PRZED włączeniem
        $stockIdx = collect($this->sent)->search(fn ($s) => str_contains($s['query'], 'inventorySetQuantities'));
        $actIdx = collect($this->sent)->search(fn ($s) => str_contains($s['query'], 'productUpdate'));
        $this->assertLessThan($actIdx, $stockIdx);

        $this->assertSame('update_stock+activate', SyncProduct::where('sku', 'A1')->value('action'));
    }

    public function test_stock_three_or_less_stays_draft(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'DRAFT', 'qty' => 3],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([['A1', '1000000000001', 3]]), 't.csv');

        $this->assertSame([], $this->activatedIds());
    }

    public function test_active_and_archived_are_not_touched(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'ACTIVE', 'qty' => 20],
            ['sku' => 'A2', 'ean' => '1000000000002', 'status' => 'ARCHIVED', 'qty' => 20],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([
            ['A1', '1000000000001', 20], ['A2', '1000000000002', 20],
        ]), 't.csv');

        $this->assertSame([], $this->activatedIds());
    }

    public function test_duplicate_of_active_product_is_skipped(): void
    {
        // Ten sam EAN co produkt już aktywny (inny SKU) → nie włączamy, żeby nie było dubla.
        $this->fakeShopify([
            ['sku' => 'OLD', 'ean' => '1000000000009', 'status' => 'ACTIVE', 'qty' => 5],
            ['sku' => 'NEW', 'ean' => '1000000000009', 'status' => 'DRAFT', 'qty' => 0],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([
            ['OLD', '1000000000009', 50], ['NEW', '1000000000009', 50],
        ]), 't.csv');

        $this->assertSame([], $this->activatedIds());
        $this->assertStringContainsString('skip_dup', SyncProduct::where('sku', 'NEW')->value('action'));
    }

    public function test_two_drafts_with_same_ean_only_one_activated(): void
    {
        $this->fakeShopify([
            ['sku' => 'D1', 'ean' => '1000000000007', 'status' => 'DRAFT', 'qty' => 0],
            ['sku' => 'D2', 'ean' => '1000000000007', 'status' => 'DRAFT', 'qty' => 0],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([
            ['D1', '1000000000007', 10], ['D2', '1000000000007', 10],
        ]), 't.csv');

        $this->assertCount(1, $this->activatedIds());
    }

    public function test_draft_without_image_is_skipped(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'DRAFT', 'qty' => 0, 'image' => false],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([['A1', '1000000000001', 12]]), 't.csv');

        $this->assertSame([], $this->activatedIds());
    }

    public function test_setting_off_disables_activation(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'DRAFT', 'qty' => 0],
        ]);
        SyncSetting::current()->update(['auto_activate_drafts' => false]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([['A1', '1000000000001', 12]]), 't.csv');

        $this->assertSame([], $this->activatedIds());
    }

    public function test_dry_run_only_reports(): void
    {
        $this->fakeShopify([
            ['sku' => 'A1', 'ean' => '1000000000001', 'status' => 'DRAFT', 'qty' => 0],
        ]);
        config(['neltools.shopify.enable_writes' => false]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([['A1', '1000000000001', 12]]), 't.csv');

        $this->assertSame([], $this->activatedIds());
        $this->assertStringContainsString('activate', SyncProduct::where('sku', 'A1')->value('action'));
    }

    public function test_action_labels_fit_mysql_column(): void
    {
        // 17.12.2026: zbyt długa nazwa akcji przerwała synchronizację na MySQL (SQLite tego nie sprawdza).
        $this->fakeShopify([
            ['sku' => 'OLD', 'ean' => '1000000000009', 'status' => 'ACTIVE', 'qty' => 5],
            ['sku' => 'NEW', 'ean' => '1000000000009', 'status' => 'DRAFT', 'qty' => 0],
        ]);

        app(SongmicsSyncService::class)->syncFromFile($this->csv([
            ['OLD', '1000000000009', 50], ['NEW', '1000000000009', 50],
        ]), 't.csv');

        foreach (SyncProduct::pluck('action') as $action) {
            $this->assertLessThanOrEqual(30, mb_strlen($action), "Akcja za długa: {$action}");
        }
    }
}
