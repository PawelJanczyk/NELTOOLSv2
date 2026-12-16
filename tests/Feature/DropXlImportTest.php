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
            'gpsr_url' => 'https://vdxl.im/gpsr.pdf', 'google_category_id' => '457', 'weight' => 31.5,
        ], $over));
    }

    private function fakeShopify(array $existingSkus = []): void
    {
        DropxlSetting::current()->update(['import_mode' => 'all']);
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
            if (str_contains($q, 'collections(')) {
                return Http::response(['data' => ['collections' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [
                    ['id' => 'gid://shopify/Collection/77', 'title' => 'Szafki RTV', 'ruleSet' => null],
                    ['id' => 'gid://shopify/Collection/88', 'title' => 'Stoliki kawowe', 'ruleSet' => ['appliedDisjunctively' => true]],
                ]]]]);
            }
            if (str_contains($q, 'collectionCreate')) {
                return Http::response(['data' => ['collectionCreate' => ['collection' => ['id' => 'gid://shopify/Collection/99', 'title' => 'Nowa'], 'userErrors' => []]]]);
            }
            if (str_contains($q, 'productUpdate')) {
                return Http::response(['data' => ['productUpdate' => ['product' => ['id' => 'x'], 'userErrors' => []]]]);
            }
            if (str_contains($q, 'productVariantsBulkUpdate')) {
                return Http::response(['data' => ['productVariantsBulkUpdate' => ['userErrors' => []]]]);
            }
            if (str_contains($q, 'tagsAdd')) {
                return Http::response(['data' => ['tagsAdd' => ['userErrors' => []]]]);
            }
            if (str_contains($q, 'publications(')) {
                return Http::response(['data' => ['publications' => ['nodes' => [
                    ['id' => 'gid://shopify/Publication/1', 'name' => 'Online Store'],
                    ['id' => 'gid://shopify/Publication/2', 'name' => 'Google & YouTube'],
                    ['id' => 'gid://shopify/Publication/3', 'name' => 'Facebook & Instagram'],
                ]]]]);
            }
            if (str_contains($q, 'publishablePublish')) {
                return Http::response(['data' => ['publishablePublish' => ['userErrors' => []]]]);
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
        DropxlSetting::current()->update(['gpsr_manufacturer' => 'Firma X, Adres 1', 'new_status' => 'draft']);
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
            ->assertSee('Wyślij do Shopify (aktywne)')->assertSee('Google Merchant')->assertSee('Szafka 1');

        $this->admin()->post('/dropxl/import')->assertRedirect('/dropxl/import');
        // zlecone, a nie zrobione w żądaniu — postęp widać od razu
        $this->admin()->getJson('/dropxl/import/postep')->assertJson(['state' => 'queued', 'running' => true, 'left' => 1, 'limit' => 1]);
        $this->admin()->get('/dropxl/import')->assertSee('Zatrzymaj import')->assertSee('możesz zamknąć');
        $this->admin()->get('/dropxl/raporty')->assertSee('Import w toku');
        // proces w tle nie wystartował (testy) — stronę popycha krok
        $this->admin()->postJson('/dropxl/import/krok')->assertOk();
        $this->assertSame(1, DropxlImport::where('status', 'created')->count());
        $this->admin()->get('/dropxl/import')->assertOk()->assertSee('w Shopify')->assertSee('otwórz w Shopify')->assertSee('Aktywuj utworzone');
        $this->admin()->getJson('/dropxl/import/postep')->assertOk()
            ->assertJson(['state' => 'completed', 'created' => 1, 'kind' => 'import'])
            ->assertJsonPath('recent.0.sku', '1')->assertJsonPath('recent.0.result', 'created');

        // raport po imporcie
        $report = \App\Models\DropxlReport::latest('id')->first();
        $this->assertSame('import', $report->kind);
        $this->assertSame('created', $report->items[0]['result']);
        $this->admin()->get('/dropxl/import')->assertSee('Zobacz raport');
        $this->admin()->get('/dropxl/raporty')->assertOk()->assertSee('Import produktów')->assertSee('dodano 1');
        $this->admin()->get('/dropxl/raporty/'.$report->id)->assertOk()->assertSee('Szafka 1')->assertSee('✓ dodany')->assertSee('admin.shopify.com', false);
        $this->admin()->get('/dropxl/raporty/'.$report->id.'?wynik=failed')->assertOk()->assertSee('Brak pozycji');

        $this->admin()->post('/dropxl/import/status-nowych', ['new_status' => 'draft'])->assertRedirect('/dropxl/import');
        $this->admin()->get('/dropxl/import')->assertOk()->assertSee('Wyślij do Shopify (jako szkice)');
    }

    public function test_imports_active_and_publishes_to_songmics_channels(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        \App\Models\SyncSetting::current()->update(['sales_channels' => 'Online Store, Facebook & Instagram']);
        $this->product('1');
        $this->fakeShopify();

        $st = app(DropXlImportService::class)->importBatch(10);

        $this->assertSame(1, $st['created']);
        $create = collect($this->sent)->first(fn ($b) => str_contains($b['query'] ?? '', 'productSet'));
        $this->assertSame('ACTIVE', $create['variables']['input']['status']);
        $pub = collect($this->sent)->first(fn ($b) => str_contains($b['query'] ?? '', 'publishablePublish'));
        $this->assertSame(['gid://shopify/Publication/1', 'gid://shopify/Publication/3'], array_column($pub['variables']['input'], 'publicationId'));
        $this->assertNull(DropxlImport::where('sku', '1')->value('message'));
    }

    public function test_earlier_drafts_can_be_activated_and_import_can_be_cancelled(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        $this->product('1');
        $this->product('2');
        $this->fakeShopify();
        DropxlImport::create(['sku' => '9', 'title' => 'Stary szkic', 'status' => 'created', 'shopify_product_id' => 'gid://shopify/Product/9', 'batch' => 1]);
        DropxlImport::create(['sku' => '8', 'title' => 'Zniknął', 'status' => 'created', 'shopify_product_id' => 'gid://shopify/Product/8', 'batch' => 1, 'missing_since' => now()]);

        $this->admin()->post('/dropxl/import/aktywuj')->assertRedirect('/dropxl/import');
        $activated = collect($this->sent)->filter(fn ($b) => str_contains($b['query'] ?? '', 'productUpdate') && ($b['variables']['input']['status'] ?? null) === 'ACTIVE');
        $this->assertSame(['gid://shopify/Product/9'], $activated->pluck('variables.input.id')->values()->all());
        $this->admin()->getJson('/dropxl/import/postep')->assertJson(['state' => 'completed', 'kind' => 'activate', 'created' => 1]);

        $svc = app(DropXlImportService::class);
        // zatrzymanie, gdy proces pracuje: przerywa przy następnym produkcie
        $svc->startJob(2);
        \Illuminate\Support\Facades\Cache::put(DropXlImportService::CANCEL_KEY, true);
        $st = $svc->work();
        $this->assertSame('cancelled', $st['state']);
        $this->assertSame(0, $st['done']);
        $this->assertSame(0, $svc->pendingLeft());
        // zatrzymanie, gdy nic nie pracuje: zamyka zlecenie od razu
        $svc->startJob(2);
        $svc->cancel();
        $this->assertSame('cancelled', $svc->status()['state']);
        $this->assertNull($svc->work());
    }

    public function test_import_blocked_when_writes_disabled(): void
    {
        config(['neltools.shopify.enable_writes' => false]);
        $this->admin()->post('/dropxl/import')->assertSessionHasErrors('import');
    }

    public function test_category_weight_collection_and_tags_are_set_and_drafts_can_be_repaired(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        DropxlCategory::create(['path' => 'Meble > Szafki RTV', 'name' => 'Szafki RTV', 'level' => 2,
            'collection_title' => 'Szafki RTV', 'extra_tags' => 'Salon, RTV']);
        $this->product('1');
        $this->fakeShopify();

        app(DropXlImportService::class)->importBatch(10);

        $input = collect($this->sent)->first(fn ($b) => str_contains($b['query'] ?? '', 'productSet'))['variables']['input'];
        $this->assertSame('gid://shopify/TaxonomyCategory/fr-9', $input['category']);   // Google 457 = szafki RTV
        $this->assertSame(31.5, $input['variants'][0]['inventoryItem']['measurement']['weight']['value']);
        $this->assertSame(['gid://shopify/Collection/77'], $input['collections']);
        $this->assertSame(['nel-import-test', 'Salon', 'RTV'], $input['tags']);
        $this->assertSame('Szafki RTV', $input['productType']);

        // uzupełnianie istniejących szkiców
        $this->sent = [];
        $this->admin()->post('/dropxl/import/uzupelnij')->assertRedirect('/dropxl/import');
        $upd = collect($this->sent)->first(fn ($b) => str_contains($b['query'] ?? '', 'productUpdate'))['variables']['input'];
        $this->assertSame('gid://shopify/TaxonomyCategory/fr-9', $upd['category']);
        $this->assertSame(['gid://shopify/Collection/77'], $upd['collectionsToJoin']);
        $this->assertTrue(collect($this->sent)->contains(fn ($b) => str_contains($b['query'] ?? '', 'productVariantsBulkUpdate')));
    }

    public function test_collections_panel_saves_and_shows_shopify_category(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        $c = DropxlCategory::create(['path' => 'Meble > Szafki RTV', 'name' => 'Szafki RTV', 'level' => 2]);
        $this->product('1');
        $this->fakeShopify();

        $this->admin()->get('/dropxl/import')->assertOk()->assertSee('Meble RTV');
        $this->admin()->post('/dropxl/import/kolekcje', ['collection' => [$c->id => 'Szafki RTV'], 'tags' => [$c->id => 'RTV']])
            ->assertRedirect('/dropxl/import');
        $this->assertSame('Szafki RTV', $c->fresh()->collection_title);
        $this->assertSame('RTV', $c->fresh()->extra_tags);
    }
}
