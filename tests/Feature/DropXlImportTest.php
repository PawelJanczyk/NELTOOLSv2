<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlImport;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DropXlImportTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function product(string $sku, array $over = []): DropxlProduct
    {
        return DropxlProduct::create(array_merge([
            'sku' => $sku, 'ean' => '87184750'.str_pad($sku, 5, '0', STR_PAD_LEFT), 'title' => "Szafka {$sku}",
            'category_path' => 'Meble > Szafki RTV', 'stock' => 20, 'b2b_price' => 100.0, 'webshop_price' => 151.99,
            'parcel_or_pallet' => 'parcel', 'packages' => 1, 'images' => ['https://vdxl.im/'.$sku.'.jpg'],
            'description_html' => '<p>Ładna szafka.</p>', 'properties_html' => '<ul><li>Kolor: biały</li></ul>',
            'gpsr_url' => 'https://vdxl.im/gpsr.pdf',
        ], $over));
    }

    private function fakeShopify(array $existingSkus = []): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);
        Http::fake(['test.myshopify.com/*' => function ($request) use ($existingSkus) {
            $body = $request->data();
            $q = $body['query'] ?? '';
            $this->sent[] = $body;
            if (str_contains($q, 'productVariants')) {
                $nodes = [];
                foreach ($existingSkus as $sku) {
                    if (str_contains($body['variables']['q'] ?? '', '"'.$sku.'"')) {
                        $nodes[] = ['sku' => $sku, 'barcode' => null, 'product' => ['id' => 'gid://shopify/Product/5', 'title' => 'Stary produkt', 'status' => 'ACTIVE']];
                    }
                }

                return Http::response(['data' => ['productVariants' => ['nodes' => $nodes]]]);
            }
            if (str_contains($q, 'productSet')) {
                return Http::response(['data' => ['productSet' => ['product' => [
                    'id' => 'gid://shopify/Product/'.(100 + count($this->sent)), 'handle' => 'x',
                    'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/1']]],
                ], 'userErrors' => []]]]);
            }
            if (str_contains($q, 'taxonomy')) {
                return Http::response(['data' => ['taxonomy' => ['categories' => ['nodes' => []]]]]);
            }

            return Http::response(['data' => []]);
        }]);
    }

    public function test_imports_as_draft_without_publishing_and_skips_duplicates_and_bad_rows(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        DropxlSetting::current()->update(['gpsr_manufacturer' => 'Firma X, Adres 1']);
        $this->product('1');
        $this->product('2');                    // już jest w sklepie
        $this->product('3', ['ean' => null]);   // brak EAN
        $this->fakeShopify(['2']);

        $st = app(DropXlImportService::class)->importBatch(10);

        $this->assertSame(['created' => 1, 'skipped' => 2, 'failed' => 0], array_intersect_key($st, array_flip(['created', 'skipped', 'failed'])));
        $this->assertSame('created', DropxlImport::where('sku', '1')->value('status'));
        $this->assertStringContainsString('Już jest w sklepie', DropxlImport::where('sku', '2')->value('message'));
        $this->assertStringContainsString('EAN', DropxlImport::where('sku', '3')->value('message'));

        $create = collect($this->sent)->first(fn ($b) => str_contains($b['query'] ?? '', 'productSet'));
        $input = $create['variables']['input'];
        $this->assertSame('DRAFT', $input['status']);
        $this->assertSame('NELHOME.pl', $input['vendor']);
        $this->assertStringContainsString('Ładna szafka', $input['descriptionHtml']);
        $this->assertStringContainsString('Producent: Firma X, Adres 1', $input['descriptionHtml']);
        $this->assertSame('dropxl', $input['metafields'][0]['value']);
        // żadnej publikacji w kanałach sprzedaży
        $this->assertFalse(collect($this->sent)->contains(fn ($b) => str_contains($b['query'] ?? '', 'publishablePublish')));

        // drugi przebieg nie wysyła ponownie tych samych produktów
        $this->assertSame([], app(DropXlImportService::class)->nextCandidates(10));
    }

    public function test_product_with_supplier_name_is_never_sent(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        $this->product('7', ['title' => 'vidaXL Szafka']);
        $this->fakeShopify();

        app(DropXlImportService::class)->importBatch(10);

        $this->assertSame('skipped', DropxlImport::where('sku', '7')->value('status'));
        $this->assertFalse(collect($this->sent)->contains(fn ($b) => str_contains($b['query'] ?? '', 'productSet')));
    }

    public function test_import_page_and_button(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        $this->product('1');
        $this->fakeShopify();

        $this->admin()->get('/dropxl/import')->assertOk()
            ->assertSee('Wyślij 10 produktów testowo')->assertSee('nie są publikowane w żadnym kanale', false)->assertSee('Szafka 1');

        $this->admin()->post('/dropxl/import')->assertRedirect('/dropxl/import');
        $this->assertSame(1, DropxlImport::where('status', 'created')->count());
        $this->admin()->get('/dropxl/import')->assertOk()->assertSee('szkic w Shopify')->assertSee('otwórz w Shopify');
        $this->admin()->getJson('/dropxl/import/postep')->assertOk()->assertJson(['state' => 'completed', 'created' => 1]);
    }

    public function test_import_blocked_when_writes_disabled(): void
    {
        config(['neltools.shopify.enable_writes' => false]);
        $this->admin()->post('/dropxl/import')->assertSessionHasErrors('import');
    }
}
