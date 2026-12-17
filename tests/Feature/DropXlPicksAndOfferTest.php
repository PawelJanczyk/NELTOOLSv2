<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlImport;
use App\Models\DropxlPick;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlImportService;
use App\Services\DropXl\DropXlOfferSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DropXlPicksAndOfferTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function product(string $sku, string $path = 'Meble > Łóżka', array $over = []): DropxlProduct
    {
        return DropxlProduct::create(array_merge([
            'sku' => $sku, 'ean' => '8718475'.str_pad($sku, 6, '0', STR_PAD_LEFT), 'title' => "Łóżko {$sku}",
            'category_path' => $path, 'stock' => 20, 'b2b_price' => 100.0, 'webshop_price' => 151.99,
            'parcel_or_pallet' => 'parcel', 'packages' => 1, 'images' => ['https://vdxl.im/'.$sku.'.jpg'],
        ], $over));
    }

    private function fakeShopify(): void
    {
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1',
            'neltools.shopify.enable_writes' => true,
        ]);
        Http::fake(['test.myshopify.com/*' => function ($request) {
            $b = $request->data();
            $this->sent[] = $b;
            $q = $b['query'] ?? '';
            if (str_contains($q, 'productVariant(id')) {
                return Http::response(['data' => ['productVariant' => ['inventoryItem' => ['id' => 'gid://shopify/InventoryItem/5']]]]);
            }
            foreach (['inventorySetQuantities', 'productVariantsBulkUpdate', 'productUpdate'] as $m) {
                if (str_contains($q, $m)) {
                    return Http::response(['data' => [$m => ['userErrors' => [], 'product' => ['id' => 'x', 'status' => 'DRAFT'], 'productVariants' => []]]]);
                }
            }
            if (str_contains($q, 'productVariants')) {
                return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
            }
            if (str_contains($q, 'publications(')) {
                return Http::response(['data' => ['publications' => ['nodes' => [['id' => 'gid://shopify/Publication/1', 'name' => 'Sklep online']]]]]);
            }
            if (str_contains($q, 'publishablePublish')) {
                return Http::response(['data' => ['publishablePublish' => ['userErrors' => []]]]);
            }

            return Http::response(['data' => []]);
        }]);
    }

    public function test_grid_checkboxes_and_filter_pick_and_import_takes_only_picked(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        foreach (['1', '2', '3'] as $s) {
            $this->product($s);
        }
        $this->product('9', 'Meble > Sofy', ['title' => 'Sofa 9']);

        $this->admin()->get('/dropxl/produkty')->assertOk()->assertSee('Łóżko 1')->assertSee('zapisują się od razu');
        $this->admin()->from('/dropxl/produkty')->post('/dropxl/produkty/wybor', ['visible' => ['1', '2', '3', '9'], 'picked' => ['2']]);
        $this->assertSame(['2'], DropxlPick::pluck('sku')->all());

        // zaznacz wszystkie z filtra (podkategoria Sofy)
        $this->admin()->post('/dropxl/produkty/zaznacz-filtr?kategoria='.urlencode('Meble > Sofy'), ['akcja' => 'zaznacz']);
        $this->assertEqualsCanonicalizing(['2', '9'], DropxlPick::pluck('sku')->all());

        // filtr „tylko zaznaczone”
        $this->admin()->get('/dropxl/produkty?wybrane=tak')->assertSee('Łóżko 2')->assertDontSee('Łóżko 1');

        // tryb domyślny: import tylko zaznaczonych
        $skus = array_column(app(DropXlImportService::class)->nextCandidates(10), 'sku');
        $this->assertEqualsCanonicalizing(['2', '9'], $skus);

        DropxlSetting::current()->update(['import_mode' => 'all']);
        $this->assertCount(4, app(DropXlImportService::class)->nextCandidates(10));
    }

    private function offerFile(array $rows, int $filler = 100000): string
    {
        $path = tempnam(sys_get_temp_dir(), 'offer');
        $h = fopen($path, 'w');
        fwrite($h, "SKU,Stock,B2B price,EAN,Webshop price,estimated_total_delivery_time,estimated_dispatch_time\n");
        foreach ($rows as $r) {
            fwrite($h, implode(',', $r)."\n");
        }
        for ($i = 0; $i < $filler; $i++) {
            fwrite($h, 'X'.$i.",1,10.00,1,15.99,5,1\n");
        }
        fclose($h);

        return $path;
    }

    private function imported(string $sku, int $stock, float $price): DropxlImport
    {
        return DropxlImport::create(['sku' => $sku, 'title' => "Łóżko {$sku}", 'status' => 'created', 'category_path' => 'Meble > Łóżka',
            'shopify_product_id' => 'gid://shopify/Product/'.$sku, 'shopify_variant_id' => 'gid://shopify/ProductVariant/'.$sku,
            'price' => $price, 'b2b_price' => 100.0, 'last_stock' => $stock, 'shopify_status' => 'active']);
    }

    public function test_offer_sync_activates_drafts_with_stock_above_three_and_publishes(): void
    {
        $this->fakeShopify();
        $this->imported('1', 10, 100.0)->update(['shopify_status' => null]);                       // stary szkic, stan 10 -> aktywny
        $this->imported('2', 10, 100.0)->update(['shopify_status' => 'draft', 'missing_since' => now()]); // wrócił do oferty -> aktywny
        $this->imported('3', 2, 100.0)->update(['shopify_status' => null]);                        // stan 2 -> bez zmian statusu
        $this->imported('4', 10, 100.0);                                                           // już aktywny -> nic
        $q = app(\App\Services\DropXl\DropXlPricing::class)->quote(100.0, 151.99, DropxlSetting::current());
        DropxlImport::query()->update(['price' => $q['price']]);

        $path = $this->offerFile([['1', 10, '100.00', '1', '151.99', 5, 1], ['2', 10, '100.00', '2', '151.99', 5, 1],
            ['3', 2, '100.00', '3', '151.99', 5, 1], ['4', 10, '100.00', '4', '151.99', 5, 1]]);
        $st = app(DropXlOfferSync::class)->runFile($path);
        @unlink($path);

        $this->assertSame(2, $st["activated"]);
        $rep = \App\Models\DropxlReport::find($st['report_id']);
        $this->assertSame('offer', $rep->kind);
        $this->assertEqualsCanonicalizing(['1', '2', '2'], array_column($rep->items, 'sku')); // 1 aktywowany, 2 wrócił + aktywowany
        $this->admin()->get('/dropxl/raporty/'.$rep->id)->assertOk()->assertSee('✓ aktywowany')->assertSee('wrócił do oferty');
        $this->assertSame(1, $st['back']);
        $activated = collect($this->sent)->filter(fn ($b) => str_contains($b['query'] ?? '', 'productUpdate') && ($b['variables']['input']['status'] ?? null) === 'ACTIVE');
        $this->assertSame(['gid://shopify/Product/1', 'gid://shopify/Product/2'], $activated->pluck('variables.input.id')->sort()->values()->all());
        $this->assertSame(2, collect($this->sent)->filter(fn ($b) => str_contains($b['query'] ?? '', 'publishablePublish'))->count());
        $this->assertSame('active', DropxlImport::where('sku', '2')->value('shopify_status'));
        $this->assertNull(DropxlImport::where('sku', '3')->value('shopify_status'));

        // drugi przebieg — nic do aktywowania
        $this->sent = [];
        $path = $this->offerFile([['1', 10, '100.00', '1', '151.99', 5, 1], ['2', 10, '100.00', '2', '151.99', 5, 1],
            ['3', 2, '100.00', '3', '151.99', 5, 1], ['4', 10, '100.00', '4', '151.99', 5, 1]]);
        $this->assertSame(0, app(DropXlOfferSync::class)->runFile($path)['activated']);
        @unlink($path);
    }

    public function test_offer_sync_updates_changed_stock_and_price_and_drafts_missing(): void
    {
        $this->fakeShopify();
        $this->imported('1', 20, 172.99);   // stan zmieni się na 0 (zostaje, wyprzedany)
        $this->imported('2', 5, 172.99);    // bez zmian
        $this->imported('3', 5, 172.99);    // znika z pliku -> szkic
        $this->imported('4', 5, 172.99);    // cena zakupu rośnie
        $q = app(\App\Services\DropXl\DropXlPricing::class)->quote(100.0, 151.99, DropxlSetting::current());
        DropxlImport::query()->update(['price' => $q['price']]);

        $path = $this->offerFile([['1', 0, '100.00', '1', '151.99', 5, 1], ['2', 5, '100.00', '2', '151.99', 5, 1], ['4', 5, '150.00', '4', '220.99', 5, 1]]);
        $st = app(DropXlOfferSync::class)->runFile($path);
        @unlink($path);

        $this->assertSame(1, $st['to_draft']);
        $this->assertSame(1, $st['price_changed']);
        $this->assertSame(0, $st['errors']);
        $this->assertSame(0, DropxlImport::where('sku', '1')->value('last_stock'));
        $this->assertNotNull(DropxlImport::where('sku', '3')->value('missing_since'));

        $calls = collect($this->sent)->pluck('query');
        $this->assertSame(2, $calls->filter(fn ($q) => str_contains($q, 'inventorySetQuantities'))->count()); // 1 (stan 0) + 3 (zniknął)
        $this->assertSame(1, $calls->filter(fn ($q) => str_contains($q, 'productUpdate'))->count());         // tylko szkic dla 3
        $this->assertFalse($calls->contains(fn ($q) => str_contains($q, 'productDelete')));                   // nic nie kasujemy
    }

    public function test_offer_sync_aborts_on_incomplete_file(): void
    {
        $this->fakeShopify();
        $this->imported('1', 5, 100.0);
        $path = $this->offerFile([['1', 0, '100.00', '1', '151.99', 5, 1]], 10);

        try {
            app(DropXlOfferSync::class)->runFile($path);
            $this->fail('Powinno przerwać');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('niepełny', $e->getMessage());
        } finally {
            @unlink($path);
        }
        $this->assertSame(5, DropxlImport::first()->last_stock);
        $this->assertFalse(collect($this->sent)->contains(fn ($b) => str_contains($b['query'] ?? '', 'inventorySetQuantities')));
    }

    public function test_offer_interval_setting(): void
    {
        $this->admin()->post('/dropxl/stany/czestotliwosc', ['offer_every_hours' => 6])->assertRedirect('/dropxl/import');
        $this->assertSame(6, DropxlSetting::current()->offer_every_hours);
        $this->admin()->post('/dropxl/stany/czestotliwosc', ['offer_every_hours' => 5])->assertSessionHasErrors('offer_every_hours');
    }

    public function test_picked_products_ignore_filters_and_leave_selection_after_import(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        DropxlSetting::current()->update(['min_stock' => 50, 'exclude_pallet' => true]);   // filtry, które wcześniej po cichu wycinały zaznaczone
        $this->product('1', 'Meble > Łóżka', ['stock' => 5]);
        $this->product('2', 'Meble > Łóżka', ['parcel_or_pallet' => 'pallet']);
        $this->product('3', 'Meble > Łóżka', ['ean' => null]);                            // trwale pominięty (brak EAN)
        $this->product('4', 'Meble > Łóżka');                                             // niezaznaczony
        foreach (['1', '2', '3'] as $sku) {
            DropxlPick::create(['sku' => $sku]);
        }
        DropxlImport::create(['sku' => '5', 'title' => 'Błąd', 'status' => 'failed', 'batch' => 1]);
        $this->product('5', 'Meble > Łóżka');
        DropxlPick::create(['sku' => '5']);                                               // poprzednio błąd -> ponowna próba, na końcu

        $svc = app(DropXlImportService::class);
        $this->assertSame(['1', '2', '3', '5'], array_column($svc->nextCandidates(10), 'sku'));
        $this->assertSame(4, $svc->pickedWaiting());

        config(['neltools.shopify.shop_domain' => 'test.myshopify.com', 'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1', 'neltools.shopify.enable_writes' => true]);
        Http::fake(['test.myshopify.com/*' => function ($request) {
            $q = $request->data()['query'] ?? '';
            if (str_contains($q, 'productSet')) {
                return Http::response(['data' => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/1', 'handle' => 'x',
                    'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/1']]]], 'userErrors' => []]]]);
            }
            if (str_contains($q, 'productVariants')) {
                return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
            }

            return Http::response(['data' => ['publications' => ['nodes' => []], 'publishablePublish' => ['userErrors' => []],
                'productUpdate' => ['userErrors' => []], 'collections' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => []]]]);
        }]);
        $st = $svc->importBatch(10);

        $this->assertSame(3, $st['created']);
        $this->assertSame(1, $st['skipped']);
        $this->assertSame([], DropxlPick::pluck('sku')->all());   // wszystkie zaimportowane / pominięte zniknęły z zaznaczonych
        $this->assertSame(0, $svc->pickedWaiting());

        $this->admin()->get('/dropxl/import')->assertOk()->assertSee('Dlaczego nie wszystkie weszły')->assertSee('Brak poprawnego kodu EAN');
        $this->admin()->get('/dropxl/produkty')->assertOk()->assertSee('w sklepie')->assertSee('pominięty');
    }

    public function test_job_imports_all_picked_in_chunks_resumes_and_toggle_saves_instantly(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        for ($i = 1; $i <= 7; $i++) {
            $this->product((string) $i);
        }
        $this->admin()->postJson('/dropxl/produkty/wybor-jeden', ['sku' => '1', 'on' => true])->assertJson(['total' => 1]);
        foreach (['2', '3', '4', '5', '6', '7'] as $sku) {
            $this->admin()->postJson('/dropxl/produkty/wybor-jeden', ['sku' => $sku, 'on' => true]);
        }
        $this->admin()->postJson('/dropxl/produkty/wybor-jeden', ['sku' => '7', 'on' => false])->assertJson(['total' => 6]);

        config(['neltools.shopify.shop_domain' => 'test.myshopify.com', 'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.location_id' => 'gid://shopify/Location/1', 'neltools.shopify.enable_writes' => true]);
        $n = 0;
        Http::fake(['test.myshopify.com/*' => function ($request) use (&$n) {
            $q = $request->data()['query'] ?? '';
            if (str_contains($q, 'productSet')) {
                $n++;

                return Http::response(['data' => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/'.$n, 'handle' => 'x',
                    'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/'.$n]]]], 'userErrors' => []]]]);
            }
            if (str_contains($q, 'productVariants')) {
                return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
            }

            return Http::response(['data' => ['publications' => ['nodes' => []], 'publishablePublish' => ['userErrors' => []],
                'productUpdate' => ['userErrors' => []], 'collections' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => []]]]);
        }]);

        // „wszystkie zaznaczone” = 6
        $this->admin()->post('/dropxl/import', ['limit' => 'wszystkie'])->assertRedirect('/dropxl/import');
        $svc = app(DropXlImportService::class);
        $this->assertSame(6, $svc->pendingLeft());

        // pierwszy kawałek (np. proces padł po 2 produktach) — zlecenie trwa dalej
        $st = $svc->work(null, 2);
        $this->assertSame('running', $st['state']);
        $this->assertSame(2, $st['done']);
        $this->assertSame(4, $svc->pendingLeft());
        $this->assertSame(4, DropxlPick::count());   // odznaczone tylko faktycznie zaimportowane

        // wznowienie dokańcza resztę, liczniki się sumują, jeden raport na całość
        $st = $svc->work();
        $this->assertSame('completed', $st['state']);
        $this->assertSame(6, $st['done']);
        $this->assertSame(6, $st['created']);
        $this->assertSame(6, $st['limit']);
        $this->assertSame(0, $svc->pendingLeft());
        $this->assertSame(0, DropxlPick::count());
        $this->assertSame(6, count(\App\Models\DropxlReport::find($st['report_id'])->items));
        $this->assertNull($svc->work());   // nic więcej do zrobienia
    }

    public function test_product_price_rule_beats_category_and_global_and_offer_sync_applies_it(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => false, 'markup_percent' => 10]); // odznaczona, a narzut dalej działa
        $this->product('1');
        $this->product('2');
        $this->product('3');
        $s = DropxlSetting::current();
        $pricing = app(\App\Services\DropXl\DropXlPricing::class);

        // B2B 100 netto + 23% VAT = 123; narzut kategorii 10% -> 135,30 -> x,99 = 135,99
        $this->assertSame(135.99, $pricing->quoteFor('2', 'Meble > Łóżka', 100.0, 151.99, $s, $pricing->categoryOverrides())['price']);

        $this->admin()->postJson('/dropxl/produkty/cena', ['sku' => '1', 'markup_percent' => 50])->assertOk()
            ->assertJson(['price' => 184.99, 'cheaper' => false]);                                       // 123 * 1,5 = 184,50 -> 184,99
        $this->admin()->postJson('/dropxl/produkty/cena', ['sku' => '3', 'fixed_price' => 149.00])->assertOk()
            ->assertJson(['price' => 149.0, 'cheaper' => true, 'profit_text' => '21']);               // 149/1,23 - 100 = 21,14
        $this->admin()->postJson('/dropxl/produkty/cena', ['sku' => '1', 'markup_percent' => -90])->assertStatus(422);
        $this->admin()->get('/dropxl/produkty')->assertOk()->assertSee('własna')->assertSee('Cena tego produktu');

        // aktualizacja cen w Shopify bierze regułę produktu
        $this->fakeShopify();
        foreach (['1', '2', '3'] as $sku) {
            $this->imported($sku, 20, 1.0);
        }
        $path = $this->offerFile([['1', 20, '100.00', '1', '151.99', 5, 1], ['2', 20, '100.00', '2', '151.99', 5, 1], ['3', 20, '100.00', '3', '151.99', 5, 1]]);
        app(DropXlOfferSync::class)->runFile($path);
        @unlink($path);
        $this->assertSame([184.99, 135.99, 149.0], array_map(fn ($sku) => (float) DropxlImport::where('sku', $sku)->value('price'), ['1', '2', '3']));

        // wyczyszczenie = wraca do kategorii
        $this->admin()->postJson('/dropxl/produkty/cena', ['sku' => '1'])->assertJson(['price' => 135.99]);
    }

    public function test_offer_button_only_queues_for_server_and_shows_progress(): void
    {
        DropxlSetting::current()->update(['offer_url' => 'https://feed.example/offer.csv']);
        Http::fake();   // nic nie może pójść w świat w trakcie żądania przeglądarki

        $this->admin()->post('/dropxl/stany')->assertRedirect('/dropxl/import')->assertSessionHas('status');
        Http::assertNothingSent();
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(DropXlOfferSync::REQUEST_KEY));
        $this->admin()->getJson('/dropxl/stany/postep')->assertJson(['state' => 'queued', 'busy' => true]);
        $this->admin()->get('/dropxl/import')->assertSee('rusza na serwerze');

        // drugie kliknięcie nie dubluje
        $this->admin()->post('/dropxl/stany')->assertSessionHas('status', fn ($m) => str_contains($m, 'już trwa'));

        // bez zlecenia komenda nic nie robi; ze zleceniem zdejmuje je i rusza
        \Illuminate\Support\Facades\Cache::forget(DropXlOfferSync::REQUEST_KEY);
        $this->artisan('dropxl:offer --zlecone')->expectsOutput('Brak zlecenia.')->assertExitCode(0);
    }
}
