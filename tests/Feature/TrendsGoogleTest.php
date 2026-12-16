<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\GoogleConnection;
use App\Models\TrendSetting;
use App\Services\Trends\MerchantBestSellersSource;
use App\Services\Trends\SearchConsoleSource;
use App\Services\Trends\TrendReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TrendsGoogleTest extends TestCase
{
    use RefreshDatabase;

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function connected(array $over = []): GoogleConnection
    {
        $c = GoogleConnection::current();
        $c->update(array_merge([
            'client_id' => 'abc.apps.googleusercontent.com', 'client_secret' => 'sekret',
            'refresh_token' => 'rt', 'access_token' => 'at', 'access_expires_at' => now()->addHour(),
            'merchant_account_id' => '123', 'search_console_site' => 'sc-domain:nelhome.pl', 'connected_at' => now(),
        ], $over));

        return $c->refresh();
    }

    private function bestSellersResponse(): array
    {
        return ['results' => [
            ['bestSellersProductClusterView' => ['rank' => '2', 'previousRank' => '5', 'title' => 'Stolik kawowy vidaXL okrągły',
                'categoryL1' => 'Meble', 'categoryL2' => 'Stoły', 'variantGtins' => ['08718475111111'], 'relativeDemand' => 'VERY_HIGH',
                'relativeDemandChange' => 'RISER']],
            ['bestSellersProductClusterView' => ['rank' => '1', 'title' => 'Sofa narożna', 'categoryL1' => 'Meble', 'variantGtins' => ['5900000000001']]],
        ]];
    }

    public function test_secrets_are_encrypted_and_client_id_validated(): void
    {
        $this->admin()->post('/google/klient', ['client_id' => 'zly', 'client_secret' => 'x'])->assertSessionHasErrors('client_id');
        $this->admin()->post('/google/klient', ['client_id' => 'abc.apps.googleusercontent.com', 'client_secret' => 'tajne'])->assertRedirect();

        $raw = \DB::table('google_connections')->first();
        $this->assertNotSame('tajne', $raw->client_secret);
        $this->assertSame('tajne', GoogleConnection::current()->client_secret);

        // pusty sekret = bez zmian
        $this->admin()->post('/google/klient', ['client_id' => 'abc.apps.googleusercontent.com', 'client_secret' => ''])->assertSessionHasNoErrors();
        $this->assertSame('tajne', GoogleConnection::current()->client_secret);
    }

    public function test_oauth_flow_connects_and_picks_single_account(): void
    {
        GoogleConnection::current()->update(['client_id' => 'abc.apps.googleusercontent.com', 'client_secret' => 'tajne']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at1', 'refresh_token' => 'rt1', 'expires_in' => 3600, 'scope' => 'x']),
            'merchantapi.googleapis.com/accounts/v1/accounts*' => Http::response(['accounts' => [['name' => 'accounts/555', 'accountId' => '555', 'accountName' => 'NELHOME']]]),
            'www.googleapis.com/webmasters/v3/sites' => Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:nelhome.pl', 'permissionLevel' => 'siteOwner']]]),
        ]);

        $res = $this->admin()->post('/google/polacz');
        $location = $res->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        $this->assertStringContainsString('access_type=offline', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        // zły state — odrzucone
        $this->admin()->withSession(['google_oauth_state' => $q['state']])->get('/google/callback?state=zly&code=c')->assertSessionHasErrors('google');

        $this->admin()->withSession(['google_oauth_state' => $q['state']])->get('/google/callback?state='.$q['state'].'&code=c')->assertSessionHasNoErrors();
        $c = GoogleConnection::current();
        $this->assertTrue($c->isConnected());
        $this->assertSame('rt1', $c->refresh_token);
        $this->assertSame('555', $c->merchant_account_id);
        $this->assertSame('sc-domain:nelhome.pl', $c->search_console_site);
    }

    public function test_expired_access_token_is_refreshed(): void
    {
        $this->connected(['access_token' => 'old', 'access_expires_at' => now()->subMinute()]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => []]),
        ]);

        app(SearchConsoleSource::class)->fetch();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'webmasters') && $r->hasHeader('Authorization', 'Bearer fresh'));
    }

    public function test_revoked_access_gives_clear_message(): void
    {
        $this->connected(['access_expires_at' => now()->subMinute()]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $r = app(MerchantBestSellersSource::class)->fetch();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Połącz z Google', $r['message']);
    }

    public function test_merchant_best_sellers_parsed_and_sorted(): void
    {
        $this->connected();
        Http::fake(['merchantapi.googleapis.com/reports/*' => Http::response($this->bestSellersResponse())]);

        $r = app(MerchantBestSellersSource::class)->fetch();

        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['items'][0]['rank']);
        $this->assertSame('Stolik kawowy okrągły', $r['items'][1]['title']); // nazwa hurtowni usunięta
        Http::assertSent(fn (Request $req) => str_contains($req->url(), 'accounts/123/reports:search')
            && str_contains($req['query'], "report_country_code = 'PL'") && str_contains($req['query'], 'report_category_id = 436'));
    }

    public function test_search_console_compares_periods(): void
    {
        $this->connected();
        Http::fakeSequence('www.googleapis.com/webmasters/*')
            ->push(['rows' => [['keys' => ['szafka rtv'], 'clicks' => 4, 'impressions' => 300, 'position' => 7.24]]])
            ->push(['rows' => [['keys' => ['szafka rtv'], 'clicks' => 1, 'impressions' => 100, 'position' => 9]]]);

        $r = app(SearchConsoleSource::class)->fetch();

        $this->assertTrue($r['ok']);
        $this->assertSame(['query' => 'szafka rtv', 'clicks' => 4, 'impressions' => 300, 'position' => 7.2, 'impressions_before' => 100], $r['items'][0]);
    }

    public function test_report_adds_direct_ean_matches_from_google_best_sellers(): void
    {
        Mail::fake();
        config(['neltools.openai.api_key' => 'sk-test', 'neltools.shopify.shop_domain' => null]);
        TrendSetting::current()->update(['google_trends_enabled' => false]);
        $this->connected();
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'product_count' => 10, 'selected' => true]);
        DropxlProduct::create(['sku' => '777', 'ean' => '8718475111111', 'title' => 'Stolik kawowy okrągły', 'category_path' => 'Meble',
            'stock' => 5, 'b2b_price' => 80, 'webshop_price' => 150, 'images' => ['https://vdxl.im/777.jpg']]);

        Http::fake([
            'merchantapi.googleapis.com/reports/*' => Http::response($this->bestSellersResponse()),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => [['keys' => ['stolik okrągły'], 'clicks' => 2, 'impressions' => 50, 'position' => 5]]]),
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['podsumowanie' => 'OK', 'tematy' => []])]]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10],
            ]),
        ]);

        $report = app(TrendReportService::class)->run(sendMail: false);

        $this->assertSame('completed', $report->status, (string) $report->error_message);
        $this->assertTrue($report->sources['merchant']['ok']);
        $this->assertTrue($report->sources['search_console']['ok']);
        $this->assertSame('Bestsellery Google Zakupy dostępne u dostawcy', $report->topics[0]->name);
        $this->assertSame(['777'], array_column($report->topics[0]->products, 'sku'));

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'openai')) {
                return false;
            }
            $payload = json_decode($r['messages'][1]['content'], true);

            return isset($payload['bestsellery_google_zakupy_polska'], $payload['zapytania_google_prowadzace_do_nelhome'])
                && ! str_contains($r['messages'][1]['content'], '8718475111111');
        });

        $this->admin()->get('/trendy')->assertOk()->assertSee('Bestsellery Google Zakupy dostępne u dostawcy')->assertSee('połączono ✓', false);
    }

    public function test_saving_merchant_registers_project_once(): void
    {
        $this->connected(['merchant_account_id' => null]);
        Http::fake([
            'merchantapi.googleapis.com/accounts/v1/accounts/999/developerRegistration' => Http::response([], 404),
            'merchantapi.googleapis.com/accounts/v1/accounts/999/developerRegistration:registerGcp' => Http::response(['gcpIds' => ['1']]),
        ]);

        $this->admin()->post('/google/wybor', ['merchant_account_id' => '999', 'search_console_site' => 'sc-domain:nelhome.pl'])->assertSessionHasNoErrors();

        $this->assertSame('999', GoogleConnection::current()->merchant_account_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':registerGcp'));
        $this->admin()->post('/google/wybor', ['merchant_account_id' => 'abc'])->assertSessionHasErrors('merchant_account_id');
    }

    public function test_panel_shows_setup_steps_when_not_connected(): void
    {
        $this->admin()->get('/trendy')->assertOk()
            ->assertSee('Opublikuj aplikację')
            ->assertSee(route('google.callback'))
            ->assertSee('Wysyłka poczty na serwerze: array');
    }
}
