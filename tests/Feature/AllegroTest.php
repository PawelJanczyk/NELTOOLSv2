<?php

namespace Tests\Feature;

use App\Models\AllegroOffer;
use App\Models\AllegroOrder;
use App\Models\AllegroSetting;
use App\Models\SyncProduct;
use App\Models\SyncRun;
use App\Services\Allegro\AllegroRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AllegroTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT = '29738e61-7f6a-11e8-ac45-09db60ede9d6';

    private const PARAMETERS = [
        ['id' => '11323', 'name' => 'Stan', 'type' => 'dictionary', 'required' => true, 'dictionary' => [['id' => '11323_1', 'value' => 'Nowy']]],
        ['id' => '1', 'name' => 'EAN (GTIN)', 'type' => 'string', 'requiredForProduct' => true, 'options' => ['describesProduct' => true, 'isGTIN' => true]],
        ['id' => '2', 'name' => 'Marka', 'type' => 'dictionary', 'requiredForProduct' => true, 'options' => ['describesProduct' => true, 'customValuesEnabled' => true, 'ambiguousValueId' => '2_x'],
            'dictionary' => [['id' => '2_x', 'value' => 'inna']]],
        ['id' => '3', 'name' => 'Kolor', 'type' => 'dictionary', 'requiredForProduct' => true, 'options' => ['describesProduct' => true], 'dictionary' => [['id' => '3_1', 'value' => 'czarny'], ['id' => '3_2', 'value' => 'biały']]],
        ['id' => '4', 'name' => 'Szerokość', 'type' => 'float', 'unit' => 'cm', 'required' => true, 'requiredForProduct' => true, 'options' => ['describesProduct' => true], 'restrictions' => ['min' => 0, 'max' => 1000, 'precision' => 2]],
        ['id' => '5', 'name' => 'Waga', 'type' => 'float', 'unit' => 'kg', 'options' => ['describesProduct' => true]],
    ];

    private array $known = [];

    /** Stan udawanego Allegro i Shopify */
    private array $offer = ['id' => '777', 'publication' => ['status' => 'ACTIVE'], 'validation' => ['errors' => []]];

    private array $catalog = [['id' => 'prod-1', 'name' => 'VASAGLE wieszak LBS15BX', 'category' => ['id' => '1', 'path' => [['id' => '1', 'name' => 'Wieszaki']]]]];

    private array $existingOffers = [];

    private array $ready = [];

    private array $cancelled = [];

    private array $shopOrders = [];

    private array $scopes = ['read_orders', 'write_orders'];

    private array $variant = ['id' => 'gid://shopify/ProductVariant/1', 'sku' => 'LBS15BX', 'barcode' => '4066353000001', 'price' => '200.00', 'inventoryQuantity' => 10,
        'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'Wieszak na ubrania z półką na buty', 'status' => 'ACTIVE', 'featuredMedia' => null, 'supplier' => ['value' => 'songmics']]];

    /** @var array<int, array{0: string, 1: string, 2: mixed}> */
    private array $calls = [];

    private ?\Closure $onOrderCreate = null;

    private ?\Closure $onOfferCreate = null;

    /** Odpowiedź dokładniejszego modelu, gdy ma być inna niż zwykłego */
    private ?\Closure $onPreciseAi = null;

    /** Odpowiedzi AI: fragment polecenia => odpowiedź */
    private array $ai = [];

    private array $media = ['https://cdn.shopify.com/a.jpg'];

    private string $html = '<p>Stalowy wieszak.</p><p>NELHOME.pl poleca</p>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['neltools.shopify.shop_domain' => 'test.myshopify.com', 'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.client_id' => null, 'neltools.openai.api_key' => null, 'neltools.shopify.enable_writes' => true]);
        Http::preventStrayRequests();
        Http::fake(['api.allegro.pl/*' => $this->allegro(...), 'test.myshopify.com/*' => $this->shopify(...), 'api.openai.com/*' => $this->openai(...),
            'cdn.shopify.com/*' => fn (Request $r) => Http::response(basename(parse_url($r->url(), PHP_URL_PATH)), 200, ['Content-Type' => 'image/jpeg'])]);
    }

    private function openai(Request $r)
    {
        $this->calls[] = ['AI', $r['messages'][0]['content'], $r['messages'][1]['content']];
        if ($this->onPreciseAi && $r['model'] === 'dokladny') {
            return ($this->onPreciseAi)($r['messages'][0]['content']);
        }
        foreach ($this->ai as $needle => $answer) {
            if (str_contains($r['messages'][0]['content'], $needle)) {
                if ($answer instanceof \Closure) {
                    $answer = $answer(base64_decode(explode(',', $r['messages'][1]['content'][2]['image_url']['url'])[1]));
                }

                return Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]]);
            }
        }

        return Http::response(['error' => ['message' => 'brak odpowiedzi']], 400);
    }

    private function allegro(Request $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $this->calls[] = [$r->method(), $path, json_decode($r->body(), true)];

        if ($r->method() === 'PATCH') {
            $body = json_decode($r->body(), true);
            if (isset($body['publication'])) {
                $this->offer['publication'] = $body['publication'];
            } elseif (($body['stock']['available'] ?? 1) === 0) {
                $this->offer['publication'] = ['status' => 'ENDED', 'endedBy' => 'EMPTY_STOCK'];
            }

            return Http::response($this->offer);
        }

        return match (true) {
            $path === '/me' => Http::response(['login' => 'nelhome_pl']),
            $path === '/sale/products' => Http::response(['products' => $this->catalog]),
            $path === '/sale/shipping-rates' => Http::response(['shippingRates' => [['id' => 'ful', 'name' => 'One Fulfillment International', 'features' => ['managedByAllegro' => true, 'isFulfillment' => true], 'marketplaces' => [['id' => 'allegro-cz']]], ['id' => 'pl', 'name' => 'Krajowy', 'marketplaces' => [['id' => 'allegro-pl']]],
                ['id' => 'zagr', 'name' => 'Z Czechami', 'marketplaces' => [['id' => 'allegro-pl'], ['id' => 'allegro-cz'], ['id' => 'allegro-hu']]]]]),
            $path === '/sale/offers' => Http::response(['offers' => $this->existingOffers]),
            $path === '/sale/matching-categories' => Http::response(['matchingCategories' => [
                ['id' => '55', 'name' => 'Wieszaki', 'parent' => ['id' => '5', 'name' => 'Przedpokój', 'parent' => null]]]]),
            in_array($path, ['/sale/categories/55/parameters', '/sale/categories/56/parameters'], true) => Http::response(['parameters' => self::PARAMETERS]),
            $path === '/sale/products/prod-9' => Http::response(['id' => 'prod-9'] + $this->known),
            $r->method() === 'POST' && $path === '/sale/product-offers' && $this->onOfferCreate !== null => ($this->onOfferCreate)($r),
            $r->method() === 'POST' && $path === '/sale/product-offers' => Http::response(
                ['id' => '777', 'publication' => ['status' => json_decode($r->body(), true)['publication']['status']]], 201),
            str_starts_with($path, '/sale/product-offers/') => Http::response($this->offer),
            $path === '/order/checkout-forms' => Http::response(['checkoutForms' => $q['status'] === 'CANCELLED' ? $this->cancelled : $this->ready]),
            str_starts_with($path, '/order/checkout-forms/') => Http::response($this->ready[0] ?? $this->cancelled[0]),
            default => Http::response([]),
        };
    }

    private function shopify(Request $r)
    {
        $q = $r['query'];
        $this->calls[] = ['GQL', $q, $r['variables'] ?? []];
        $node = $this->variant;

        return match (true) {
            str_contains($q, 'accessScopes') => Http::response(['data' => ['currentAppInstallation' => ['accessScopes' => array_map(fn ($s) => ['handle' => $s], $this->scopes)]]]),
            str_contains($q, 'orderCreate') => $this->onOrderCreate ? ($this->onOrderCreate)($r)
                : Http::response(['data' => ['orderCreate' => ['order' => ['id' => 'gid://shopify/Order/5', 'name' => '#1005'], 'userErrors' => []]]]),
            str_contains($q, 'orders(first') => Http::response(['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $this->shopOrders]]]),
            str_contains($q, 'tagsAdd') => Http::response(['data' => ['tagsAdd' => ['userErrors' => []]]]),
            str_contains($q, 'collections(') => Http::response(['data' => ['collections' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => [
                ['id' => 'gid://shopify/Collection/44', 'title' => 'Wieszaki', 'productsCount' => ['count' => 2]], ['id' => 'gid://shopify/Collection/45', 'title' => 'Pusta', 'productsCount' => ['count' => 0]]]]]]),
            str_contains($q, 'products(') => Http::response(['data' => ['products' => ['pageInfo' => ['hasNextPage' => empty($r['variables']['after']) && empty($r['variables']['before']), 'hasPreviousPage' => false, 'startCursor' => 's1', 'endCursor' => 'e1'], 'nodes' => [
                ['title' => 'Wieszak na ubrania', 'featuredMedia' => null, 'supplier' => ['value' => 'songmics'], 'variants' => ['nodes' => [['sku' => 'LBS15BX', 'title' => 'Default Title', 'price' => '200.00', 'inventoryQuantity' => 10]]]],
                ['title' => 'Szafka', 'featuredMedia' => null, 'supplier' => null, 'variants' => ['nodes' => [['sku' => 'SZ-1', 'barcode' => '590123', 'title' => 'biała', 'price' => '100.00', 'inventoryQuantity' => 4]]]]]]]]),
            str_contains($q, 'productVariants(') => Http::response(['data' => ['productVariants' => ['nodes' => [$node]]]]),
            str_contains($q, '... on Product {') => Http::response(['data' => ['nodes' => [['id' => 'gid://shopify/Product/1', 'media' => ['nodes' => array_map(fn ($u) => ['preview' => ['image' => ['url' => $u]]], $this->media)]]]]]),
            str_contains($q, 'nodes(ids') => Http::response(['data' => ['nodes' => [$node]]]),
            str_contains($q, 'descriptionHtml') => Http::response(['data' => ['product' => ['descriptionHtml' => $this->html,
                'media' => ['nodes' => array_map(fn ($u) => ['preview' => ['image' => ['url' => $u]]], $this->media)]]]]),
            default => Http::response(['data' => []]),
        };
    }

    private function connect(array $over = []): AllegroSetting
    {
        $s = AllegroSetting::current();
        $s->update($over + ['client_id' => 'cid', 'client_secret' => 'tajne', 'refresh_token' => 'r1', 'access_token' => 'a1',
            'access_expires_at' => now()->addHours(5), 'connected_at' => now(), 'account_login' => 'nelhome_pl']);

        return $s->refresh();
    }

    private function listed(array $over = []): AllegroOffer
    {
        return AllegroOffer::create($over + ['sku' => 'LBS15BX', 'ean' => '4066353000001', 'shopify_product_id' => 'gid://shopify/Product/1',
            'shopify_variant_id' => 'gid://shopify/ProductVariant/1', 'title' => 'Wieszak na ubrania z półką na buty', 'supplier' => 'songmics', 'shop_price' => 200, 'shop_stock' => 10,
            'product_id' => 'prod-1', 'status' => 'listed', 'allegro_offer_id' => '777', 'allegro_status' => 'ACTIVE', 'sent_price' => 220.99, 'sent_stock' => 8]);
    }

    private function form(array $over = []): array
    {
        return array_replace_recursive([
            'id' => self::CHECKOUT, 'status' => 'READY_FOR_PROCESSING', 'messageToSeller' => 'Proszę dzwonić',
            'buyer' => ['login' => 'kupujacy1', 'email' => 'abc@allegromail.pl'],
            'payment' => ['type' => 'ONLINE', 'paidAmount' => ['amount' => '456.98', 'currency' => 'PLN']],
            'delivery' => ['address' => ['firstName' => 'Jan', 'lastName' => 'Kowalski', 'street' => 'Długa 1', 'city' => 'Poznań', 'zipCode' => '60-001', 'countryCode' => 'PL', 'phoneNumber' => '500600700'],
                'method' => ['name' => 'Kurier'], 'cost' => ['amount' => '15.00', 'currency' => 'PLN']],
            'invoice' => ['required' => true, 'address' => ['street' => 'Długa 1', 'city' => 'Poznań', 'zipCode' => '60-001', 'company' => ['name' => 'Firma', 'taxId' => '1234567890']]],
            'lineItems' => [['id' => 'l1', 'offer' => ['id' => '777', 'name' => 'Wieszak', 'external' => ['id' => 'LBS15BX']], 'quantity' => 2,
                'price' => ['amount' => '220.99', 'currency' => 'PLN'], 'boughtAt' => now()->toIso8601ZuluString()]],
            'summary' => ['totalToPay' => ['amount' => '456.98', 'currency' => 'PLN']],
        ], $over);
    }

    private function run_(bool $force = true): string
    {
        return app(AllegroRunner::class)->run($force);
    }

    private function sent(string $method, string $needle = ''): array
    {
        return array_values(array_map(fn ($c) => $c[2], array_filter($this->calls, fn ($c) => $c[0] === $method && ($needle === '' || str_contains($c[1], $needle)))));
    }

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    public function test_connecting_stores_encrypted_tokens_and_rejects_foreign_state(): void
    {
        Http::fake(['allegro.pl/auth/oauth/token' => Http::response(['access_token' => 'acc-1', 'refresh_token' => 'ref-1', 'expires_in' => 43199])]);
        $this->admin()->post(route('allegro.client'), ['client_id' => 'cid', 'client_secret' => 'tajne-haslo'])->assertSessionHasNoErrors();
        $to = $this->admin()->post(route('allegro.connect'))->headers->get('Location');
        $this->assertStringStartsWith('https://allegro.pl/auth/oauth/authorize?', $to);
        parse_str(parse_url($to, PHP_URL_QUERY), $q);

        $this->admin()->get(route('allegro.callback', ['code' => 'x', 'state' => 'obcy']))->assertSessionHasErrors('allegro');
        $this->assertFalse(AllegroSetting::current()->isConnected());

        $this->admin()->post(route('allegro.connect'));
        $this->admin()->get(route('allegro.callback', ['code' => 'x', 'state' => session('allegro_oauth_state')]))->assertSessionHasNoErrors();
        $s = AllegroSetting::current();
        $this->assertTrue($s->isConnected());
        $this->assertSame('nelhome_pl', $s->account_login);
        $raw = json_encode(\DB::table('allegro_settings')->first());
        foreach (['tajne-haslo', 'acc-1', 'ref-1'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->admin()->get(route('allegro.index'))->assertOk()->assertSee('nelhome_pl')->assertDontSee('tajne-haslo');
    }

    public function test_expired_token_is_refreshed_and_rotated_and_revoked_access_disconnects(): void
    {
        Http::fake(['allegro.pl/auth/oauth/token' => Http::sequence()
            ->push(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 43199])
            ->push(['error' => 'invalid_grant'], 400)]);
        $this->connect(['access_expires_at' => now()->subMinute()]);
        $this->assertSame('nelhome_pl', app(\App\Services\Allegro\AllegroClient::class)->get('/me')['login']);
        $this->assertSame('r2', AllegroSetting::current()->refresh_token);

        AllegroSetting::current()->update(['access_expires_at' => now()->subMinute()]);
        $this->listed();
        $this->assertStringContainsString('Oferty: 1', $this->run_());
        $this->assertFalse(AllegroSetting::current()->isConnected());
        $this->assertStringContainsString('Połącz z Allegro', AllegroSetting::current()->last_error);
    }

    public function test_product_goes_from_sku_to_offer_with_higher_price(): void
    {
        $this->connect(['shipping_rates_id' => 'ship-1', 'gpsr' => ['songmics' => ['producer' => 'p-1', 'person' => null, 'safety' => 'Montuj zgodnie z instrukcją.']]]);
        $this->admin()->post(route('allegro.products.add'), ['skus' => "lbs15bx, NIEMA1"])->assertSessionHasErrors('skus');
        $o = AllegroOffer::sole();
        $this->assertSame(['LBS15BX', 'matching'], [$o->sku, $o->status]);

        $this->assertTrue(AllegroRunner::hasWork());
        $this->run_(false);
        $this->assertSame(['ready', 'prod-1'], [$o->refresh()->status, $o->product_id]);
        $this->assertSame([], $this->sent('POST')); // samo dodanie niczego nie wystawia

        $this->admin()->post(route('allegro.products.bulk'), ['ids' => [$o->id], 'action' => 'draft'])->assertSessionHasNoErrors();
        $this->run_(false);
        [$body] = $this->sent('POST');
        $this->assertSame('INACTIVE', $body['publication']['status']);
        $this->assertSame('220.99', $body['sellingMode']['price']['amount']); // 200 + 10% → do ,99
        $this->assertSame(8, $body['stock']['available']);                    // 10 − zapas 2
        $this->assertSame('LBS15BX', $body['external']['id']);
        $this->assertSame(['type' => 'ID', 'id' => 'p-1'], $body['productSet'][0]['responsibleProducer']);
        $this->assertSame('TEXT', $body['productSet'][0]['safetyInformation']['type']);
        $this->assertSame('<p>Stalowy wieszak.</p>', $body['description']['sections'][0]['items'][0]['content']);
        $this->assertSame(['https://cdn.shopify.com/a.jpg'], $body['images']);
        $this->assertSame(['listed', '777', 'INACTIVE'], [$o->refresh()->status, $o->allegro_offer_id, $o->allegro_status]);

        // Publikacja szkicu nie tworzy drugiej oferty
        $this->admin()->post(route('allegro.products.bulk'), ['ids' => [$o->id], 'action' => 'publish']);
        $this->run_(false);
        $this->assertCount(1, $this->sent('POST'));
        $this->assertTrue($o->refresh()->isLive());
        $this->admin()->get(route('allegro.index'))->assertOk()->assertSee('Aktywna')->assertSee('220,99');
    }

    public function test_existing_offer_with_same_sku_is_linked_instead_of_duplicated(): void
    {
        $this->connect();
        $this->existingOffers = [['id' => '777', 'external' => ['id' => 'LBS15BX'], 'publication' => ['status' => 'ACTIVE']]];
        $o = $this->listed(['status' => 'queued', 'publish_as' => 'ACTIVE', 'allegro_offer_id' => null, 'allegro_status' => null]);
        $this->run_(false);
        $this->assertSame([], $this->sent('POST'));
        $this->assertSame(['listed', '777'], [$o->refresh()->status, $o->allegro_offer_id]);
    }

    public function test_missing_catalog_product_and_low_stock_are_explained(): void
    {
        $this->connect();
        $this->catalog = [];
        $o = $this->listed(['status' => 'matching', 'allegro_offer_id' => null, 'product_id' => null, 'allegro_status' => null]);
        $this->run_(false);
        $this->assertSame('no_match', $o->refresh()->status);

        $this->variant['inventoryQuantity'] = 2;
        $o->update(['status' => 'queued', 'publish_as' => 'ACTIVE', 'product_id' => 'prod-1']);
        $this->run_(false);
        $this->assertSame('ready', $o->refresh()->status);
        $this->assertStringContainsString('Czeka na towar', $o->message);
        $this->assertSame([], $this->sent('POST'));
    }

    public function test_missing_barcode_is_taken_from_songmics_feed(): void
    {
        $this->variant['barcode'] = null;
        $run = SyncRun::create(['source_type' => 'url']);
        SyncProduct::create(['sync_run_id' => $run->id, 'sku' => 'LBS15BX', 'ean' => '0194343284309', 'comparison_status' => 'existing']);
        $this->admin()->post(route('allegro.products.add'), ['skus' => 'LBS15BX'])->assertSessionHasNoErrors();
        $this->assertSame('0194343284309', AllegroOffer::first()->ean);

        // produkt dodany wcześniej bez kodu dostaje go przy szukaniu w katalogu
        AllegroOffer::first()->update(['ean' => null, 'status' => 'matching']);
        $this->connect();
        $this->run_();
        $o = AllegroOffer::first();
        $this->assertSame(['0194343284309', 'ready'], [$o->ean, $o->status]);
    }

    public function test_sync_sends_only_changes_and_pauses_and_resumes_on_stock(): void
    {
        $this->connect(['sync_enabled' => true]);
        $o = $this->listed();
        $this->run_();
        $this->assertSame([], $this->sent('PATCH')); // nic się nie zmieniło

        $this->variant = ['price' => '250.00', 'inventoryQuantity' => 6] + $this->variant;
        $this->run_();
        $body = $this->sent('PATCH')[0];
        $this->assertSame('275.99', $body['sellingMode']['price']['amount']);
        $this->assertSame(4, $body['stock']['available']);
        $this->assertArrayNotHasKey('publication', $body);

        $this->variant['product']['status'] = 'DRAFT'; // produkt ukryty w sklepie
        $this->run_();
        $this->assertSame(0, $this->sent('PATCH')[1]['stock']['available']);
        $this->assertSame('EMPTY_STOCK', $o->refresh()->ended_by);
        $this->run_();
        $this->assertCount(2, $this->sent('PATCH')); // nie ponawiamy

        $this->variant['product']['status'] = 'ACTIVE';
        $this->run_();
        $this->assertSame('ACTIVE', $this->sent('PATCH')[2]['publication']['status']);
        $this->assertSame(4, $this->sent('PATCH')[2]['stock']['available']);
    }

    public function test_offer_ended_by_user_is_not_touched(): void
    {
        $this->connect();
        $this->listed();
        $this->offer['publication'] = ['status' => 'ENDED', 'endedBy' => 'USER'];
        $this->variant['inventoryQuantity'] = 50;
        $this->run_();
        $this->assertSame([], $this->sent('PATCH'));
    }

    public function test_own_percent_and_fixed_price(): void
    {
        $this->connect();
        $o = $this->listed();
        $this->admin()->post(route('allegro.products.update', $o), ['price_percent' => 20, 'fixed_price' => ''])->assertSessionHasNoErrors();
        $this->run_();
        $this->assertSame('240.99', $this->sent('PATCH')[0]['sellingMode']['price']['amount']);
        $this->admin()->post(route('allegro.products.update', $o), ['fixed_price' => '199.50']);
        $this->run_();
        $this->assertSame('199.50', $this->sent('PATCH')[1]['sellingMode']['price']['amount']);
    }

    public function test_order_is_created_once_and_tagged(): void
    {
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subHour()]);
        $this->listed();
        $this->ready = [$this->form()];
        $this->run_();
        $this->run_();

        $created = $this->sent('GQL', 'orderCreate');
        $this->assertCount(1, $created);
        $order = $created[0]['order'];
        $this->assertSame(['allegro'], $order['tags']);
        $this->assertSame(['allegro', self::CHECKOUT], [$order['sourceName'], $order['sourceIdentifier']]);
        $this->assertSame('gid://shopify/ProductVariant/1', $order['lineItems'][0]['variantId']);
        $this->assertSame('220.99', $order['lineItems'][0]['priceSet']['shopMoney']['amount']);
        $this->assertSame('456.98', $order['transactions'][0]['amountSet']['shopMoney']['amount']);
        $this->assertArrayNotHasKey('email', $order); // Shopify nie może pisać do klientów Allegro
        $this->assertStringContainsString('NIP 1234567890', $order['note']);
        $this->assertSame('DECREMENT_IGNORING_POLICY', $created[0]['options']['inventoryBehaviour']);
        $this->assertFalse($created[0]['options']['sendReceipt']);
        $row = AllegroOrder::sole();
        $this->assertSame(['created', '#1005'], [$row->status, $row->shopify_order_name]);
        $this->assertStringNotContainsString('Kowalski', json_encode($row->getAttributes()));
        $this->admin()->get(route('allegro.index'))->assertOk()->assertSee('#1005');
    }

    public function test_orders_from_before_enabling_are_skipped_and_cod_is_unpaid(): void
    {
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subHour()]);
        $old = $this->form();
        $old['lineItems'][0]['boughtAt'] = now()->subDay()->toIso8601ZuluString();
        $cod = $this->form(['id' => 'cod-1', 'payment' => ['type' => 'CASH_ON_DELIVERY']]);
        unset($cod['payment']['paidAmount']);
        $this->ready = [$old, $cod];
        $this->run_();
        $created = $this->sent('GQL', 'orderCreate');
        $this->assertCount(1, $created);
        $this->assertSame('PENDING', $created[0]['order']['financialStatus']);
        $this->assertArrayNotHasKey('transactions', $created[0]['order']);
        $this->assertStringContainsString('PŁATNOŚĆ PRZY ODBIORZE', $created[0]['order']['note']);
    }

    public function test_lost_response_does_not_duplicate_order(): void
    {
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subHour()]);
        $this->ready = [$this->form()];
        $this->onOrderCreate = fn () => Http::response('timeout', 504);
        $this->run_();
        $this->assertSame('error', AllegroOrder::sole()->status);

        $this->shopOrders = [['id' => 'gid://shopify/Order/9', 'name' => '#1009', 'sourceIdentifier' => self::CHECKOUT]];
        $this->travel(16)->minutes();
        $this->run_();
        $this->assertCount(1, $this->sent('GQL', 'orderCreate'));
        $this->assertSame(['created', '#1009'], [AllegroOrder::sole()->status, AllegroOrder::sole()->shopify_order_name]);
    }

    public function test_rejected_phone_is_dropped_and_retried(): void
    {
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subHour()]);
        $this->ready = [$this->form()];
        $this->onOrderCreate = fn ($r) => Http::response(['data' => ['orderCreate' => isset($r['variables']['order']['shippingAddress']['phone'])
            ? ['order' => null, 'userErrors' => [['field' => ['order'], 'message' => 'Phone is invalid']]]
            : ['order' => ['id' => 'gid://shopify/Order/6', 'name' => '#1006'], 'userErrors' => []]]]);
        $this->run_();
        $this->assertSame('created', AllegroOrder::sole()->status);
    }

    public function test_cancelled_order_is_tagged_and_flagged(): void
    {
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subHour()]);
        $this->ready = [$this->form()];
        $this->run_();
        $this->cancelled = [$this->form(['status' => 'CANCELLED'])];
        $this->ready = [];
        $this->run_();
        $this->assertSame(['allegro-anulowane'], $this->sent('GQL', 'tagsAdd')[0]['tags']);
        $this->assertSame('cancelled', AllegroOrder::sole()->status);
        $this->run_();
        $this->assertCount(1, $this->sent('GQL', 'tagsAdd'));
    }

    public function test_orders_need_shopify_permission_and_automation_is_off_by_default(): void
    {
        $this->connect();
        $this->assertFalse(AllegroRunner::hasWork());
        $this->scopes = ['read_orders'];
        $this->admin()->post(route('allegro.automation'), ['orders_enabled' => 1])->assertSessionHasErrors('allegro');
        $this->assertFalse(AllegroSetting::current()->orders_enabled);

        $this->scopes[] = 'write_orders';
        $this->admin()->post(route('allegro.automation'), ['orders_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(AllegroSetting::current()->orders_enabled);
        $this->assertNotNull(AllegroSetting::current()->orders_since);
        $this->assertTrue(AllegroRunner::hasWork());
    }

    public function test_live_offer_cannot_be_removed_and_settings_save(): void
    {
        $this->connect();
        $o = $this->listed();
        $this->admin()->post(route('allegro.products.bulk'), ['ids' => [$o->id], 'action' => 'remove']);
        $this->assertNotNull($o->fresh());

        $this->admin()->post(route('allegro.settings'), ['price_percent' => 15, 'rounding_mode' => 'full_pln', 'stock_reserve' => 1, 'vat_percent' => 23, 'content_source' => 'catalog',
            'handling_time' => 'P3D', 'gpsr' => ['songmics' => ['producer' => 'p-9', 'person' => '', 'safety' => 'Ostrożnie.']]])->assertSessionHasNoErrors();
        $s = AllegroSetting::current();
        $this->assertSame(['p-9', null, 'Ostrożnie.'], array_values(array_replace(['producer' => 0, 'person' => 0, 'safety' => 0], $s->gpsrFor('songmics'))));
        $this->assertSame('catalog', $s->content_source);
    }

    /** Automat włączony, AI odpowiada, produkt czeka na dopasowanie. */
    private function auto(array $ai = []): AllegroOffer
    {
        config(['neltools.openai.api_key' => 'sk-test']);
        $this->connect(['auto_enabled' => true, 'access_expires_at' => now()->addDays(2)]);
        $this->html = '<p>Czarny wieszak VASAGLE, wymiary 72 x 33,7 x 183 cm.</p>';
        $this->ai = $ai + [
            'Porównujesz' => ['choice' => 1],
            'krótką polską nazwę' => ['name' => 'wieszak stojący'],
            'Wybierz jedną kategorię' => ['choice' => 1],
            'Wypełniasz' => ['values' => ['3' => ['Czarny'], '4' => ['72'], '5' => ['9.5']]],
            'Sprawdzasz zdjęcie' => ['overlay_text' => '', 'icons' => false],
        ];

        return $this->listed(['title' => 'Wieszak stojący VASAGLE czarny', 'status' => 'matching', 'allegro_offer_id' => null, 'product_id' => null, 'allegro_status' => null]);
    }

    public function test_auto_creates_missing_product_and_skips_images_with_text(): void
    {
        $this->catalog = [];
        $this->media = ['https://cdn.shopify.com/a.jpg?v=1', 'https://cdn.shopify.com/b.jpg', 'https://cdn.shopify.com/c.jpg', 'https://cdn.shopify.com/d.jpg'];
        $o = $this->auto(['Sprawdzasz zdjęcie' => fn (string $file) => [
            'a.jpg' => ['overlay_text' => 'Łatwy montaż', 'icons' => false],
            'b.jpg' => ['overlay_text' => '72 cm 183cm VASAGLE by SONGMICS HOME', 'icons' => false],
            'c.jpg' => ['overlay_text' => '', 'icons' => true],
            'd.jpg' => [], // bez oceny też odpada
        ][$file]]);
        $this->run_(false);

        [$body] = $this->sent('POST');
        $product = $body['productSet'][0]['product'];
        $this->assertArrayNotHasKey('id', $product);
        $this->assertSame(['Wieszak stojący VASAGLE czarny', ['id' => '55']], [$product['name'], $product['category']]);
        $this->assertSame([
            ['id' => '1', 'values' => ['4066353000001']],
            ['id' => '2', 'valuesIds' => ['2_x'], 'values' => ['VASAGLE']],
            ['id' => '3', 'valuesIds' => ['3_1']],
            ['id' => '4', 'values' => ['72']],
        ], $product['parameters']); // wagi 9.5 nie ma w opisie, więc jej nie wysyłamy
        $this->assertSame([['https://cdn.shopify.com/b.jpg'], ['https://cdn.shopify.com/b.jpg']], [$product['images'], $body['images']]);
        $this->assertSame('ACTIVE', $body['publication']['status']);
        $this->assertSame(['listed', '777'], [$o->refresh()->status, $o->allegro_offer_id]);
        $this->admin()->get(route('allegro.index'))->assertOk()->assertSee('Nowy produkt na Allegro (Przedpokój &gt; Wieszaki)', false);
    }

    public function test_auto_reports_missing_data_instead_of_guessing(): void
    {
        $this->catalog = [];
        $o = $this->auto(['Wypełniasz' => ['values' => ['3' => ['czarny'], '4' => ['80']]]]);
        $this->run_(false);
        $this->assertSame([], $this->sent('POST'));
        $this->assertSame('no_match', $o->refresh()->status);
        $this->assertStringContainsString('Szerokość', $o->message);
        $this->assertStringNotContainsString('Kolor', $o->message);
    }

    public function test_auto_completes_catalog_product_and_holds_wrong_one(): void
    {
        $this->catalog = [['id' => 'prod-1', 'name' => 'Wieszak', 'category' => ['id' => '55', 'path' => []],
            'parameters' => [['id' => '1', 'values' => ['4066353000001']], ['id' => '2', 'valuesLabels' => ['VASAGLE']], ['id' => '3', 'valuesIds' => ['3_1']]]]];
        $o = $this->auto();
        $this->run_(false);
        $this->assertSame(['id' => 'prod-1', 'parameters' => [['id' => '4', 'values' => ['72']]]], $this->sent('POST')[0]['productSet'][0]['product']);
        $asked = collect(Http::recorded())->map(fn ($r) => json_encode($r[0]->data(), JSON_UNESCAPED_UNICODE))->first(fn ($b) => str_contains($b, 'Porównujesz'));
        $this->assertStringContainsString('Kod producenta: '.$o->sku, $asked);

        $o->refresh()->update(['status' => 'matching', 'allegro_offer_id' => null, 'product_id' => null]);
        $this->ai['Porównujesz'] = ['choice' => 0, 'reason' => 'Inna marka.'];
        $this->run_(false);
        $this->run_(false);
        $this->assertCount(1, $this->sent('POST'));
        $this->assertSame(['ready', false], [$o->refresh()->status, $o->verified]);
        $this->assertStringContainsString('Inna marka.', $o->message);
        $this->admin()->get(route('allegro.index'))->assertSee('Do sprawdzenia');
    }

    public function test_auto_waits_for_stock_and_then_lists(): void
    {
        $this->variant['inventoryQuantity'] = 1;
        $o = $this->auto();
        $this->catalog[0]['category']['id'] = '1';
        $this->run_(false);
        $this->assertSame([], $this->sent('POST'));
        $this->assertStringContainsString('Czeka na towar', $o->refresh()->message);

        $this->variant['inventoryQuantity'] = 9;
        $this->run_();
        $this->assertCount(1, $this->sent('POST'));
        $this->assertSame('listed', $o->refresh()->status);
    }

    public function test_product_known_to_allegro_is_used_instead_of_new_one(): void
    {
        $this->catalog = [];
        $this->known = ['name' => 'Wieszak', 'category' => ['id' => '1', 'path' => []]];
        $o = $this->auto();
        $this->onOfferCreate = fn () => Http::response(['errors' => [['code' => 'PARAMETER_MISMATCH', 'message' => 'x', 'metadata' => ['productId' => 'prod-9']]]], 422);
        $this->run_(false);
        $this->assertSame(['ready', 'prod-9', true], [$o->refresh()->status, $o->product_id, $o->verified]);
        $this->onOfferCreate = null;
        $this->run_(false);
        $this->assertSame(['id' => 'prod-9'], $this->sent('POST')[1]['productSet'][0]['product']);
    }

    public function test_product_known_under_other_ean_is_found_by_code_from_error(): void
    {
        $this->catalog = [];
        $o = $this->auto();
        $this->onOfferCreate = function () {
            $this->catalog = [['id' => 'prod-8', 'name' => 'Wieszak', 'category' => ['id' => '1', 'path' => []]]];

            return Http::response(['errors' => [['code' => 'X', 'userMessage' => 'Niepoprawna wartość parametru EAN/ISBN/ISSN (225693) dla produktu w ofercie. Prawidłowa wartość parametru dla produktu to: "194343644554, 0194343644554".']]], 422);
        };
        $this->run_(false);
        $this->assertSame(['ready', 'prod-8', true], [$o->refresh()->status, $o->product_id, $o->verified]);
    }

    public function test_ai_failure_never_publishes_and_is_retried_later(): void
    {
        $o = $this->auto();
        $answers = $this->ai;
        $this->ai = [];
        $this->run_(false);
        $this->assertSame('error', $o->refresh()->status);
        $this->ai = $answers;
        $this->run_();
        $this->assertSame([], $this->sent('POST'));
        $this->travel(7)->hours();
        $this->run_();
        $this->run_();
        $this->assertCount(1, $this->sent('POST'));
    }

    public function test_enabling_auto_needs_ai_and_rechecks_waiting_products(): void
    {
        $this->connect();
        $o = $this->listed(['status' => 'ready', 'allegro_offer_id' => null, 'allegro_status' => null]);
        $this->admin()->post(route('allegro.automation'), ['auto_enabled' => 1])->assertSessionHasErrors('allegro');
        config(['neltools.openai.api_key' => 'sk-test']);
        $this->admin()->post(route('allegro.automation'), ['auto_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(AllegroSetting::current()->auto_enabled);
        $this->assertSame('matching', $o->refresh()->status);
    }

    public function test_products_are_picked_from_shop_by_category(): void
    {
        $this->listed();
        $this->admin()->get(route('allegro.browse', ['q' => 'wieszak OR "czarny"', 'sort' => 'stock']))->assertOk()
            ->assertSee('Wieszaki (2)')->assertDontSee('Pusta (0)')->assertSee('Szafka – biała')->assertSee('value="110.99"', false)->assertSee('Już na liście')
            ->assertSee('value="SZ-1"', false)->assertDontSee('value="LBS15BX"', false)->assertSee('after=e1', false)->assertDontSee('Poprzednia strona');
        $asked = fn () => collect($this->calls)->filter(fn ($c) => $c[0] === 'GQL' && str_contains($c[1], 'ProductSortKeys'))->pluck(2)->values();
        $vars = $asked()->last();
        $this->assertSame(['status:active AND inventory_total:>2 AND wieszak AND czarny', 'INVENTORY_TOTAL', true], [$vars['q'], $vars['sort'], $vars['reverse']]);
        $this->admin()->get(route('allegro.browse', ['in_stock' => 0, 'before' => 's1']))->assertOk();
        $vars = $asked()->last();
        $this->assertSame(['status:active', 30, 's1'], [$vars['q'], $vars['last'], $vars['before']]);
        $this->assertArrayNotHasKey('first', $vars);

        // kategoria: pobierana w całości (dwie strony po 2 produkty), a stan i słowa sprawdza panel
        $this->calls = [];
        $this->admin()->get(route('allegro.browse', ['category' => '44', 'q' => 'szafka']))->assertOk()->assertSee('Szafka – biała')->assertDontSee('Wieszak na ubrania');
        $this->assertSame(['status:active AND collection_id:44', null, 'e1'], [$asked()[0]['q'], $asked()[0]['after'], $asked()[1]['after']]);
        AllegroSetting::current()->update(['stock_reserve' => 5]);
        $this->admin()->get(route('allegro.browse', ['category' => '44']))->assertSee('Wieszak na ubrania')->assertDontSee('Szafka – biała');
        $this->admin()->get(route('allegro.browse', ['category' => '44', 'in_stock' => 0, 'after' => '30']))->assertSee('Nie ma takich produktów')->assertSee('before=0', false);
        $this->assertCount(2, $asked()); // kolejne widoki z pamięci
    }

    public function test_own_price_is_set_while_picking_products(): void
    {
        $this->connect();
        $this->admin()->get(route('allegro.browse'))->assertSee('data-default="110.99"', false)->assertSee('https://allegro.pl/listing?string=590123&amp;order=pd', false);
        $this->admin()->post(route('allegro.products.add'), ['skus' => 'LBS15BX', 'prices' => ['LBS15BX' => 'tanio']])->assertSessionHasErrors('prices.LBS15BX');
        $this->admin()->post(route('allegro.products.add'), ['skus' => 'LBS15BX', 'prices' => ['LBS15BX' => '189.50']])->assertSessionHasNoErrors();
        $this->assertSame(189.5, AllegroOffer::sole()->fixed_price);
        $this->admin()->get(route('allegro.browse'))->assertSee('189,50 zł')->assertSee('#oferta-'.AllegroOffer::sole()->id, false);
        // ponowne dodanie bez ceny nie kasuje ustalonej
        $this->admin()->post(route('allegro.products.add'), ['skus' => 'LBS15BX']);
        $this->assertSame(189.5, AllegroOffer::sole()->fixed_price);
    }

    public function test_stopped_products_are_approved_in_bulk(): void
    {
        $this->catalog[0]['category']['id'] = '1';
        $this->catalog[0]['images'] = [['url' => 'https://a.allegroimg.com/karta.jpg']];
        $a = $this->auto(['Porównujesz' => ['choice' => 0, 'reason' => 'Inny kolor.']]);
        $base = ['status' => 'no_match', 'allegro_offer_id' => null, 'allegro_status' => null, 'product_id' => null];
        $b = $this->listed(['sku' => 'B', 'problem' => 'photos', 'status' => 'error'] + $base);
        $c = $this->listed(['sku' => 'C', 'problem' => 'data', 'message' => 'Brak: Waga'] + $base);
        $d = $this->listed(['sku' => 'D', 'problem' => 'data'] + $base);
        $e = $this->listed(['sku' => 'E', 'status' => 'error', 'message' => 'Inny błąd'] + $base);
        $this->run_(false);
        $this->assertSame(['catalog', false], [$a->refresh()->problem, $a->verified]);

        $this->admin()->get(route('allegro.index'))->assertSee('Zatrzymane produkty (5)');
        $this->admin()->get(route('allegro.review'))->assertOk()->assertSee('karta.jpg', false)->assertSee('Inny kolor.')->assertDontSee('Automat tego nie wystawi')
            ->assertSee('Zdjęcia do wyboru (1)')->assertSee('images['.$b->id.'][]', false)->assertSee('Brak: Waga')->assertSee('Inny błąd');

        $this->admin()->post(route('allegro.review.save'), ['action' => 'approve'])->assertSessionHasErrors('ids');
        $this->admin()->post(route('allegro.review.save'), ['action' => 'approve', 'ids' => [$a->id, $b->id, $c->id, $d->id, $e->id],
            'product' => [$a->id => 'prod-1'], 'images' => [$b->id => ['https://cdn.shopify.com/a.jpg']], 'notes' => [$c->id => 'waga 5 kg', $d->id => ' ']])
            ->assertSessionHasErrors('ids')->assertSessionHas('status', fn ($m) => str_contains($m, 'Zatwierdzono: 4'));
        $this->assertSame(['prod-1', 'matching'], [$a->refresh()->confirmed_product_id, $a->status]);
        $this->assertSame([['https://cdn.shopify.com/a.jpg'], 'waga 5 kg', 'no_match', 'matching'], [$b->refresh()->images, $c->refresh()->notes, $d->refresh()->status, $e->refresh()->status]);

        $this->admin()->post(route('allegro.review.save'), ['action' => 'remove', 'ids' => [$d->id]]);
        $this->assertNull($d->fresh());
    }

    public function test_selected_products_are_sold_abroad_with_own_or_converted_prices(): void
    {
        $this->connect(['shipping_rates_id' => 'pl']);
        $o = $this->listed();
        $this->listed(['sku' => 'INNY', 'allegro_offer_id' => null, 'allegro_status' => null, 'status' => 'no_match']);
        $this->offer['additionalMarketplaces'] = ['allegro-cz' => ['publication' => ['state' => 'APPROVED'], 'sellingMode' => ['price' => ['amount' => '1290.00', 'currency' => 'CZK']]],
            'allegro-hu' => ['publication' => ['state' => 'REFUSED', 'refusalReasons' => [['code' => 'VQR007_CATEGORY_NOT_VISIBLE_IN_NAVIGATION_TREE']]]]];

        $this->admin()->get(route('allegro.foreign'))->assertOk()->assertSee('Z Czechami (Czechy, Węgry)')->assertDontSee('One Fulfillment')->assertDontSee('Krajowy (');
        $this->admin()->post(route('allegro.foreign.save'), ['action' => 'on', 'ids' => [$o->id]])->assertSessionHasErrors('shipping_rates_id');
        $this->admin()->post(route('allegro.foreign.save'), ['action' => 'on', 'shipping_rates_id' => 'zagr'])->assertSessionHasErrors('ids');
        $this->admin()->post(route('allegro.foreign.save'), ['action' => 'on', 'ids' => [$o->id], 'shipping_rates_id' => 'zagr'])->assertSessionHasNoErrors();
        $this->run_(false);
        $body = $this->sent('PATCH')[0];
        $this->assertSame('zagr', $body['delivery']['shippingRates']['id']);
        $this->assertArrayNotHasKey('additionalMarketplaces', $body);
        $this->admin()->get(route('allegro.foreign'))->assertSee('Widoczna')->assertSee('1290.00 CZK')->assertSee('ta kategoria nie jest dostępna w tym kraju');

        $this->calls = [];
        $this->run_();
        $this->assertSame([], $this->sent('PATCH'));

        $this->admin()->post(route('allegro.foreign.save'), ['action' => 'prices', 'prices' => [$o->id => ['allegro-cz' => '1199', 'allegro-hu' => '19990.4']]])->assertSessionHasNoErrors();
        $this->run_();
        $this->assertSame([['additionalMarketplaces' => ['allegro-cz' => ['sellingMode' => ['price' => ['amount' => '1199.00', 'currency' => 'CZK']]],
            'allegro-hu' => ['sellingMode' => ['price' => ['amount' => '19990', 'currency' => 'HUF']]]]]], $this->sent('PATCH'));

        $this->calls = [];
        $this->admin()->post(route('allegro.foreign.save'), ['action' => 'off', 'ids' => [$o->id], 'prices' => [$o->id => ['allegro-cz' => '']]]);
        $this->run_();
        $this->assertSame([['delivery' => ['shippingRates' => ['id' => 'pl']]]], $this->sent('PATCH'));
        $this->assertNull($o->refresh()->markets);
        $this->assertEquals(1199, $o->market_prices['allegro-cz']);
    }

    public function test_foreign_order_is_converted_and_marked(): void
    {
        Http::fake(['api.nbp.pl/*' => Http::response(['rates' => [['mid' => 0.1741]]])]);
        $this->connect(['orders_enabled' => true, 'orders_since' => now()->subDay(), 'vat_percent' => 23]);
        $this->listed();
        $this->ready = [$this->form(['marketplace' => ['id' => 'allegro-cz'], 'payment' => ['paidAmount' => ['amount' => '2697.00', 'currency' => 'CZK']],
            'delivery' => ['address' => ['countryCode' => 'CZ'], 'cost' => ['amount' => '115.00', 'currency' => 'CZK']],
            'lineItems' => [['price' => ['amount' => '1291.00', 'currency' => 'CZK']]], 'summary' => ['totalToPay' => ['amount' => '2697.00', 'currency' => 'CZK']]])];
        $this->run_();
        $order = collect($this->calls)->first(fn ($c) => $c[0] === 'GQL' && str_contains($c[1], 'orderCreate'))[2]['order'];
        $this->assertSame('224.76', $order['lineItems'][0]['priceSet']['shopMoney']['amount']);
        // 2 × 224,76 + 20,02 = 469,54; zapłacone 469,55 różni się tylko zaokrągleniem
        $this->assertSame('469.54', $order['transactions'][0]['amountSet']['shopMoney']['amount']);
        $this->assertSame(['allegro', 'allegro-zagranica'], $order['tags']);
        $this->assertStringContainsString('WYSYŁKA ZA GRANICĘ (CZ)', $order['note']);
        $this->assertStringContainsString('2697.00 CZK', $order['note']);
        $this->assertStringNotContainsString('Uwaga: na Allegro', $order['note']);
        $this->assertEquals(469.55, \App\Models\AllegroOrder::first()->total);
    }

    public function test_new_product_is_rebuilt_in_category_required_by_allegro(): void
    {
        $this->catalog = [];
        $o = $this->auto();
        $this->onOfferCreate = fn (Request $r) => json_decode($r->body(), true)['productSet'][0]['product']['category']['id'] === '55'
            ? Http::response(['errors' => [['userMessage' => 'Produkt już istnieje w Katalogu. Aby wystawić ofertę, zmień kategorię `Wieszaki` (55) na `Szafki na buty` (56).']]], 422)
            : Http::response(['id' => '777', 'publication' => ['status' => 'ACTIVE']], 201);
        $this->run_(false);
        $this->assertSame(['queued', 'Szafki na buty'], [$o->refresh()->status, $o->product_data['category']]);
        $this->run_(false);
        $this->assertSame('listed', $o->refresh()->status);
    }

    public function test_same_photo_does_not_hide_wrong_card_data(): void
    {
        $this->catalog[0]['parameters'][] = ['name' => 'Marka', 'valuesLabels' => ['Relaxdays']];
        $o = $this->auto();
        $this->run_(false);
        $this->assertSame([false, 'catalog'], [$o->refresh()->verified, $o->problem]);
        $this->assertStringContainsString('Relaxdays', $o->message);
        $this->assertSame([], $this->sent('POST', 'product-offers'));

        array_pop($this->catalog[0]['parameters']);
        $this->catalog[0]['parameters'][] = ['name' => 'Marka', 'valuesLabels' => ['Songmics']];
        $o->update(['status' => 'matching']);
        $this->ai['Porównujesz'] = ['choice' => 1, 'category_ok' => false, 'quantity_ok' => true, 'size_ok' => true, 'reason' => 'Karta to podstawka pod kadzidła.'];
        $this->run_(false);
        $this->assertStringContainsString('kadzidła', $o->refresh()->message);

        $o->update(['status' => 'matching']);
        $this->ai['Porównujesz'] = ['choice' => 1, 'category_ok' => true, 'quantity_ok' => true, 'size_ok' => true, 'reason' => ''];
        $this->run_(false);
        $this->assertSame('listed', $o->refresh()->status);
    }

    public function test_low_stock_is_waiting_not_error_and_rejected_extra_parameters_are_dropped(): void
    {
        $o = $this->auto();
        $this->catalog[0]['category']['id'] = '55';
        $this->onOfferCreate = fn (Request $r) => isset(json_decode($r->body(), true)['productSet'][0]['product']['parameters'])
            ? Http::response(['errors' => [['userMessage' => 'Niepoprawna wartość parametru Marka (Songmics) dla produktu w ofercie. Wybrany produkt nie ma ustawionej wartości tego parametru.']]], 422)
            : Http::response(['id' => '777', 'publication' => ['status' => 'ACTIVE']], 201);
        $this->run_(false);
        $this->assertSame('queued', $o->refresh()->status);
        $this->run_(false);
        $this->assertSame(['listed', null], [$o->refresh()->status, $o->message]);

        $this->variant['inventoryQuantity'] = 1;
        $o->update(['status' => 'queued', 'publish_as' => 'ACTIVE', 'allegro_offer_id' => null, 'allegro_status' => null]);
        $this->run_(false);
        $this->assertSame(['ready', 'wait'], [$o->refresh()->status, $o->group(0)]);
        $this->assertStringContainsString('Czeka na towar', $o->message);
    }

    public function test_photo_with_text_on_packaging_gets_second_opinion_and_missing_model_falls_back(): void
    {
        $this->catalog = [];
        $o = $this->auto(['Sprawdzasz zdjęcie' => ['overlay_text' => 'Hasło', 'icons' => false]]);
        config(['neltools.openai.vision_model' => 'dokladny']);
        $this->onPreciseAi = fn (string $system) => Http::response(['choices' => [['message' => ['content' => json_encode(['overlay_text' => '', 'icons' => false])]]]]);
        $this->run_(false);
        $this->assertSame('listed', $o->refresh()->status);

        $o->update(['status' => 'matching', 'allegro_offer_id' => null, 'allegro_status' => null]);
        $this->onPreciseAi = fn () => Http::response(['error' => ['message' => 'model_not_found']], 404);
        $this->run_(false);
        $this->assertSame(['error', 'photos'], [$o->refresh()->status, $o->problem]);
    }

    public function test_missing_dimension_is_read_from_photo(): void
    {
        $this->catalog = [];
        $o = $this->auto(['Odczytujesz dane' => ['facts' => ['szerokość 72 cm']]]);
        $this->html = '<p>Czarny wieszak.</p>';
        $this->run_(false);
        $this->assertContains(['id' => '4', 'values' => ['72']], $this->sent('POST')[0]['productSet'][0]['product']['parameters']);
        $this->assertSame('listed', $o->refresh()->status);
    }

    public function test_seller_fixes_missing_data_photos_and_reserve(): void
    {
        $this->catalog = [];
        $this->variant['inventoryQuantity'] = 1;
        $o = $this->auto(['Sprawdzasz zdjęcie' => ['overlay_text' => 'Łatwy montaż', 'icons' => true]]);
        $this->html = '<p>Czarny wieszak.</p>';
        $this->run_(false);
        $this->assertSame('no_match', $o->refresh()->status);
        $this->admin()->get(route('allegro.index'))->assertSee(route('allegro.products.fix', $o), false)->assertSee('Wymagają uwagi (1)');
        $this->admin()->get(route('allegro.products.fix', $o))->assertOk()->assertSee('Szerokość')->assertSee('a.jpg');

        $this->admin()->post(route('allegro.products.fix.save', $o), ['notes' => 'szerokość 72 cm', 'stock_reserve' => 0, 'images' => ['https://cdn.shopify.com/a.jpg']])->assertSessionHasNoErrors();
        $this->run_(false);
        [$body] = $this->sent('POST');
        $this->assertSame([['https://cdn.shopify.com/a.jpg'], 1], [$body['images'], $body['stock']['available']]);
        $this->assertContains(['id' => '4', 'values' => ['72']], $body['productSet'][0]['product']['parameters']);
        $this->admin()->get(route('allegro.products.fix', $o->refresh()))->assertOk()->assertDontSee('Brakujące dane');
    }

    public function test_seller_confirms_catalog_product_and_its_photos_are_used(): void
    {
        $this->catalog[0]['category']['id'] = '1';
        $o = $this->auto(['Porównujesz' => ['choice' => 0, 'reason' => 'Inny kolor.'], 'Sprawdzasz zdjęcie' => ['overlay_text' => 'Hasło reklamowe', 'icons' => false]]);
        $this->run_(false);
        $this->assertFalse($o->refresh()->verified);
        $this->admin()->get(route('allegro.products.fix', $o))->assertSee('To ten sam produkt')->assertSee('report/prod-1', false);
        $this->admin()->post(route('allegro.products.fix.save', $o), ['confirmed_product_id' => 'obcy'])->assertSessionHasErrors('confirmed_product_id');
        $this->admin()->post(route('allegro.products.fix.save', $o), ['confirmed_product_id' => 'prod-1'])->assertSessionHasNoErrors();
        $this->run_(false);
        [$body] = $this->sent('POST');
        $this->assertSame('prod-1', $body['productSet'][0]['product']['id']);
        $this->assertArrayNotHasKey('images', $body);
    }

    public function test_panel_requires_login_and_info_page_is_public(): void
    {
        $this->get('/allegro')->assertRedirect(route('login'));
        $this->get('/allegro/wybierz')->assertRedirect(route('login'));
        $this->get('/allegro-info')->assertOk()->assertSee('NELTOOLS');
    }
}
