<?php

namespace Tests\Feature;

use App\Mail\TrendReportMail;
use App\Models\DropxlCategory;
use App\Models\DropxlImport;
use App\Models\DropxlPick;
use App\Models\DropxlProduct;
use App\Models\TrendKeyword;
use App\Models\TrendReport;
use App\Models\TrendSetting;
use App\Services\Trends\GoogleTrendsSource;
use App\Services\Trends\TrendAnalyst;
use App\Services\Trends\TrendCatalogMatcher;
use App\Services\Trends\TrendReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TrendsAgentTest extends TestCase
{
    use RefreshDatabase;

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function product(string $sku, string $title, string $path = 'Dom i ogród > Meble > Stoliki', array $over = []): DropxlProduct
    {
        return DropxlProduct::create(array_merge([
            'sku' => $sku, 'ean' => '87184750'.$sku, 'title' => $title, 'category_path' => $path, 'stock' => 10,
            'b2b_price' => 100.0, 'webshop_price' => 199.0, 'parcel_or_pallet' => 'parcel', 'packages' => 1,
            'images' => ['https://vdxl.im/'.$sku.'.jpg'],
        ], $over));
    }

    private function seedCatalog(): void
    {
        DropxlCategory::create(['path' => 'Dom i ogród', 'name' => 'Dom i ogród', 'level' => 1, 'product_count' => 500, 'selected' => false]);
        DropxlCategory::create(['path' => 'Dom i ogród > Meble', 'parent_path' => 'Dom i ogród', 'name' => 'Meble', 'level' => 2, 'product_count' => 300, 'selected' => true]);
        DropxlCategory::create(['path' => 'Dom i ogród > Ogród', 'parent_path' => 'Dom i ogród', 'name' => 'Ogród', 'level' => 2, 'product_count' => 200, 'selected' => false]);
        $this->product('1001', 'Stolik kawowy okrągły, ratan, naturalny');
        $this->product('1002', 'Stolik kawowy, czarny, 80 cm');
        $this->product('1003', 'Stolik kawowy ratanowy bez zdjęć', over: ['images' => []]);
        $this->product('1004', 'Stolik kawowy ratan bez stanu', over: ['stock' => 0]);
        $this->product('1005', 'Stolik kawowy ratan bez EAN', over: ['ean' => null]);
        $this->product('1006', 'Szafka nocna, biała');
        $this->product('1007', 'Stolik kawowy ratan już w sklepie');
        DropxlImport::create(['sku' => '1007', 'title' => 'Stolik', 'status' => 'created']);
    }

    private function fakeHttp(array $topics, int $trendsStatus = 200): void
    {
        $explore = ")]}'\n".json_encode(['widgets' => [['id' => 'TIMESERIES', 'token' => 'tok', 'request' => ['x' => 1]]]]);
        $points = [];
        for ($i = 0; $i < 90; $i++) {
            $points[] = ['value' => [$i < 76 ? 20 : 40, 10, 10, 10, 10]];
        }
        $multiline = ")]}',\n".json_encode(['default' => ['timelineData' => $points]]);

        Http::fake([
            'trends.google.com/trends/api/explore*' => Http::response($explore, $trendsStatus),
            'trends.google.com/trends/api/widgetdata/*' => Http::response($multiline, 200),
            'trends.google.com/*' => Http::response('ok', 200),
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'podsumowanie' => 'Rośnie zainteresowanie stolikami z vidaXL ratanu.',
                    'tematy' => $topics,
                ], JSON_UNESCAPED_UNICODE)]]],
                'usage' => ['prompt_tokens' => 20000, 'completion_tokens' => 3000],
            ]),
        ]);
    }

    private function configure(): void
    {
        config(['neltools.openai.api_key' => 'sk-test', 'neltools.trends.pause_ms' => 0, 'neltools.shopify.shop_domain' => null]);
        $s = TrendSetting::current();
        $s->update(['keywords' => "stolik kawowy\nszafka nocna\nłóżko\nkomoda\nlustro\nleżak"]);
    }

    public function test_full_report_matches_catalog_and_sends_mail(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']); // prawdziwa wysyłka ustawiona
        $this->configure();
        $this->seedCatalog();
        $this->fakeHttp([
            ['nazwa' => 'Okrągły stolik kawowy z ratanu', 'kierunek' => 'rosnie', 'podstawa' => 'dane',
                'dlaczego' => 'Fraza „stolik kawowy” +100%.', 'slowa' => ['stolik kaw', 'ratan'], 'kategorie' => ['Dom i ogród > Meble', 'Nie istnieje']],
            ['nazwa' => 'Leżaki ogrodowe', 'kierunek' => 'sezonowy', 'podstawa' => 'opinia_ai',
                'dlaczego' => 'Przed sezonem.', 'slowa' => ['leżak'], 'kategorie' => ['Dom i ogród > Ogród']],
        ]);

        $report = app(TrendReportService::class)->run();

        $this->assertSame('completed', $report->status, (string) $report->error_message);
        $this->assertStringNotContainsStringIgnoringCase('vidaxl', $report->summary);
        $this->assertSame(6, TrendKeyword::whereNotNull('growth_percent')->count());
        $this->assertEqualsWithDelta(100.0, TrendKeyword::where('keyword', 'stolik kawowy')->value('growth_percent'), 0.1);
        $this->assertTrue($report->sources['google_trends']['ok']);
        $this->assertFalse($report->sources['sales']['ok']); // Shopify nieskonfigurowane — raport i tak powstaje
        $this->assertGreaterThan(0, $report->cost_pln);

        $topic = $report->topics[0];
        $skus = array_column($topic->products, 'sku');
        $this->assertSame('1001', $skus[0]);            // najwięcej trafień (stolik kaw + ratan)
        $this->assertContains('1002', $skus);
        $this->assertNotContains('1003', $skus);         // bez zdjęć
        $this->assertNotContains('1004', $skus);         // bez stanu
        $this->assertNotContains('1005', $skus);         // bez EAN
        $this->assertNotContains('1007', $skus);         // już w sklepie
        $this->assertNotContains('1006', $skus);
        $this->assertSame(['Dom i ogród > Meble'], array_column($topic->categories, 'path'));
        $this->assertTrue($topic->categories[0]['selected']);
        $this->assertGreaterThan(0, $topic->products[0]['price']);

        $garden = $report->topics[1];
        $this->assertSame('opinia_ai', $garden->basis);
        $this->assertSame([], $garden->products);
        $this->assertFalse($garden->categories[0]['selected']);

        Mail::assertSent(TrendReportMail::class, fn ($m) => $m->hasTo('sklep@nelhome.pl'));
        $this->assertNotNull($report->emailed_at);
    }

    public function test_google_trends_rate_limit_does_not_break_report(): void
    {
        Mail::fake();
        $this->configure();
        $this->seedCatalog();
        $this->fakeHttp([['nazwa' => 'Stoliki', 'slowa' => ['stolik'], 'kategorie' => []]], 429);

        $report = app(TrendReportService::class)->run(sendMail: false);

        $this->assertSame('completed', $report->status);
        $this->assertFalse($report->sources['google_trends']['ok']);
        $this->assertStringContainsString('429', $report->sources['google_trends']['message']);
        $this->assertCount(1, $report->topics);
        Mail::assertNothingSent();
    }

    public function test_keywords_rotate_between_reports(): void
    {
        $this->configure();
        $this->fakeHttp([]);
        $s = TrendSetting::current();
        $s->update(['trends_per_run' => 5]);

        app(GoogleTrendsSource::class)->refresh($s);
        $this->assertSame(5, $s->refresh()->trends_offset);
        $this->assertNull(TrendKeyword::where('keyword', 'leżak')->first());

        app(GoogleTrendsSource::class)->refresh($s);
        $this->assertNotNull(TrendKeyword::where('keyword', 'leżak')->first());
    }

    public function test_growth_and_decode(): void
    {
        $this->assertSame(['growth_percent' => null, 'recent_avg' => null], GoogleTrendsSource::growth([1, 2, 3]));
        $g = GoogleTrendsSource::growth(array_merge(array_fill(0, 76, 10), array_fill(0, 14, 15)));
        $this->assertEqualsWithDelta(50.0, $g['growth_percent'], 0.01);
        $this->assertSame(['a' => 1], GoogleTrendsSource::decode(")]}',\n{\"a\":1}"));
    }

    public function test_ai_output_is_sanitised(): void
    {
        $topics = TrendAnalyst::normalizeTopics([
            ['nazwa' => '<b>Stolik vidaXL</b>', 'kierunek' => 'dziwny', 'podstawa' => 'x', 'slowa' => ['ab', 'stolik kaw'], 'kategorie' => ['A', 'B']],
            ['bez' => 'nazwy'],
        ], ['A']);

        $this->assertCount(1, $topics);
        $this->assertSame('Stolik', $topics[0]['name']);
        $this->assertSame('rosnie', $topics[0]['direction']);
        $this->assertSame('opinia_ai', $topics[0]['basis']);
        $this->assertSame(['stolik kaw'], $topics[0]['search_terms']);
        $this->assertSame(['A'], $topics[0]['categories']);
    }

    public function test_multi_word_stems_need_all_words(): void
    {
        $this->seedCatalog();
        $m = app(TrendCatalogMatcher::class)->match(['szafk nocn'], []);
        $this->assertSame(['1006'], array_column($m['products'], 'sku'));
        $this->assertSame([], app(TrendCatalogMatcher::class)->match(['ab'], [])['products']);
    }

    public function test_schedule_uses_polish_time(): void
    {
        $s = TrendSetting::current();
        $this->assertSame(['07:00', '15:00'], $s->times());
        // 06:00 UTC w grudniu = 07:00 w Polsce
        $this->assertTrue(TrendReportService::isDue($s, Carbon::parse('2026-12-17 06:00:00', 'UTC')));
        $this->assertFalse(TrendReportService::isDue($s, Carbon::parse('2026-12-17 07:00:00', 'UTC')));
        $s->update(['enabled' => false]);
        $this->assertFalse(TrendReportService::isDue($s, Carbon::parse('2026-12-17 06:00:00', 'UTC')));
    }

    public function test_panel_refresh_pick_and_settings(): void
    {
        $this->seedCatalog();
        $this->admin()->get('/trendy')->assertOk()->assertSee('Nie ma jeszcze żadnego raportu');

        $this->admin()->post('/trendy/odswiez')->assertRedirect('/trendy');
        $this->admin()->post('/trendy/odswiez');
        $this->assertSame(1, TrendReport::where('status', 'queued')->count());
        $this->admin()->getJson('/trendy/postep')->assertJson(['pending' => true]);

        $this->admin()->post('/trendy/wybor', ['sku' => ['1001', '1002', '1001']])->assertRedirect();
        $this->assertSame(2, DropxlPick::count());

        $this->admin()->post('/trendy/ustawienia', [
            'report_times' => '8:00; 16:30', 'email' => 'sklep@nelhome.pl', 'keywords' => "Komoda\nkomoda\n\nbiurko",
            'enabled' => '1', 'google_trends_enabled' => '1',
        ])->assertRedirect();
        $s = TrendSetting::current();
        $this->assertSame(['08:00', '16:30'], $s->times());
        $this->assertSame(['komoda', 'biurko'], $s->keywordList());

        $this->admin()->post('/trendy/ustawienia', ['report_times' => 'rano'])->assertSessionHasErrors('report_times');
    }

    public function test_panel_shows_report(): void
    {
        Mail::fake();
        $this->configure();
        $this->seedCatalog();
        DropxlPick::create(['sku' => '1002']);
        $this->fakeHttp([['nazwa' => 'Okrągły stolik kawowy', 'kierunek' => 'rosnie', 'podstawa' => 'dane',
            'slowa' => ['stolik kaw'], 'kategorie' => ['Dom i ogród > Ogród']]]);
        app(TrendReportService::class)->run(sendMail: false);

        $this->admin()->get('/trendy')->assertOk()
            ->assertSee('Okrągły stolik kawowy')
            ->assertSee('Stolik kawowy okrągły, ratan, naturalny')
            ->assertSee('✓ w wyborze', false)
            ->assertSee('nie jest zaznaczona w DropXL')
            ->assertDontSee('vidaXL');
    }
}
