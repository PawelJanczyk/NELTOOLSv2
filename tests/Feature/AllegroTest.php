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

    protected function setUp(): void
    {
        parent::setUp();
        config(['neltools.shopify.shop_domain' => 'test.myshopify.com', 'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.client_id' => null, 'neltools.shopify.enable_writes' => true]);
        Http::preventStrayRequests();
        Http::fake(['api.allegro.pl/*' => $this->allegro(...), 'test.myshopify.com/*' => $this->shopify(...)]);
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
            $path === '/sale/offers' => Http::response(['offers' => $this->existingOffers]),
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
            str_contains($q, 'productVariants(') => Http::response(['data' => ['productVariants' => ['nodes' => [$node]]]]),
            str_contains($q, 'nodes(ids') => Http::response(['data' => ['nodes' => [$node]]]),
            str_contains($q, 'descriptionHtml') => Http::response(['data' => ['product' => ['descriptionHtml' => '<p>Stalowy wieszak.</p><p>NELHOME.pl poleca</p>',
                'media' => ['nodes' => [['preview' => ['image' => ['url' => 'https://cdn.shopify.com/a.jpg']]]]]]]]),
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
        $this->assertSame('error', $o->refresh()->status);
        $this->assertStringContainsString('Za mały stan', $o->message);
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

    public function test_panel_requires_login_and_info_page_is_public(): void
    {
        $this->get('/allegro')->assertRedirect(route('login'));
        $this->get('/allegro-info')->assertOk()->assertSee('NELTOOLS');
    }
}
