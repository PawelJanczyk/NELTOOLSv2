<?php

namespace Tests\Feature;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DropXlSyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://feed.vidaxl.io/api/v1/feeds/download/SECRET-KEY-123/PL/vidaXL_pl_dropshipping.csv.zip';

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function csvBody(): string
    {
        return "SKU,Title,Category,Image 1,Stock,B2B price,Webshop price,EAN\n"
            ."A1,Szafka,Meble > Szafki RTV,https://vdxl.im/1.jpg,5,100.00,151.99,8718475000001\n";
    }

    public function test_sources_are_saved_encrypted_and_shown_masked(): void
    {
        config(['neltools.dropxl.feed_url' => null]);
        $this->admin()->post('/dropxl/zrodlo', ['feed_url' => self::URL])->assertRedirect('/dropxl');

        $this->assertSame(self::URL, DropxlSetting::current()->feedUrl());
        $raw = DB::table('dropxl_settings')->value('feed_url');
        $this->assertStringNotContainsString('SECRET-KEY-123', $raw);

        $this->admin()->get('/dropxl')->assertOk()
            ->assertDontSee('SECRET-KEY-123')
            ->assertSee('/download/••••••/PL/vidaXL_pl_dropshipping.csv.zip', false);

        // puste pole nie kasuje zapisanego linku
        $this->admin()->post('/dropxl/zrodlo', ['feed_url' => ''])->assertRedirect('/dropxl');
        $this->assertSame(self::URL, DropxlSetting::current()->feedUrl());
    }

    public function test_sync_button_requires_feed_url(): void
    {
        config(['neltools.dropxl.feed_url' => null]);
        $this->admin()->post('/dropxl/synchronizuj')->assertSessionHasErrors('dropxl');
        $this->assertSame(0, DropxlCatalogRun::count());
    }

    public function test_sync_button_queues_one_run_and_scheduler_executes_it(): void
    {
        DropxlSetting::current()->update(['feed_url' => self::URL]);
        Http::fake(['feed.vidaxl.io/*' => Http::response($this->csvBody(), 200)]);

        $this->admin()->post('/dropxl/synchronizuj')->assertRedirect('/dropxl');
        $this->admin()->post('/dropxl/synchronizuj'); // drugi klik nie dubluje
        $this->assertSame(1, DropxlCatalogRun::where('status', 'queued')->count());
        $this->admin()->get('/dropxl')->assertSee('Czeka na uruchomienie');

        $this->artisan('dropxl:catalog --queued')->assertSuccessful();

        $run = DropxlCatalogRun::first();
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->rows_total);
        $this->assertSame('vidaXL_pl_dropshipping.csv.zip', $run->source);
        $this->assertNull($run->error_message);
    }

    public function test_queued_command_does_nothing_without_request(): void
    {
        Http::fake();
        $this->artisan('dropxl:catalog --queued')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_failed_download_marks_queued_run_as_failed(): void
    {
        DropxlSetting::current()->update(['feed_url' => self::URL]);
        Http::fake(['feed.vidaxl.io/*' => Http::response('nope', 500)]);
        app(DropXlCatalogService::class)->requestSync();

        $this->artisan('dropxl:catalog --queued')->assertFailed();

        $run = DropxlCatalogRun::first();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('HTTP 500', $run->error_message);
        $this->assertStringNotContainsString('SECRET-KEY-123', $run->error_message);
    }

    public function test_stale_running_run_is_marked_failed_and_new_sync_can_start(): void
    {
        DropxlSetting::current()->update(['feed_url' => self::URL]);
        $old = DropxlCatalogRun::create(['status' => 'running', 'started_at' => now()->subHours(5)]);
        DB::table('dropxl_catalog_runs')->where('id', $old->id)->update(['updated_at' => now()->subMinutes(30)]);

        $run = app(DropXlCatalogService::class)->requestSync();

        $this->assertSame('queued', $run->status);
        $this->assertSame(1, DropxlCatalogRun::where('status', 'failed')->count());
    }

    public function test_running_run_with_recent_progress_is_not_marked_stale(): void
    {
        DropxlCatalogRun::create(['status' => 'running', 'started_at' => now()->subHours(1)]);
        app(DropXlCatalogService::class)->failStaleRuns();
        $this->assertSame(1, DropxlCatalogRun::where('status', 'running')->count());
    }

    public function test_status_endpoint_reports_progress(): void
    {
        DropxlCatalogRun::create(['status' => 'completed', 'rows_total' => 1000, 'started_at' => now()->subDay()]);
        DropxlCatalogRun::create(['status' => 'running', 'stage' => 'czytanie', 'rows_total' => 500, 'rows_expected' => 1000,
            'products_stored' => 42, 'started_at' => now()->subMinutes(3)]);

        $this->admin()->getJson('/dropxl/postep')->assertOk()
            ->assertJson(['status' => 'running', 'stage' => 'czytanie', 'rows' => 500, 'stored' => 42, 'percent' => 56]);
    }

    public function test_cancel_stops_queued_run_and_queued_command_skips_it(): void
    {
        DropxlSetting::current()->update(['feed_url' => self::URL]);
        Http::fake();
        app(DropXlCatalogService::class)->requestSync();

        $this->admin()->post('/dropxl/anuluj')->assertRedirect('/dropxl');
        $this->assertSame('cancelled', DropxlCatalogRun::first()->status);

        $this->artisan('dropxl:catalog --queued')->assertSuccessful();
        Http::assertNothingSent();
        $this->admin()->get('/dropxl')->assertOk()->assertSee('anulowana');
    }

    public function test_panel_warns_when_scheduler_is_not_running(): void
    {
        $this->admin()->get('/dropxl')->assertOk()->assertSee('Harmonogram serwera nie działa');

        \Illuminate\Support\Facades\Cache::forever(DropXlCatalogService::SCHEDULER_KEY, now()->timestamp);
        $this->admin()->get('/dropxl')->assertOk()->assertDontSee('Harmonogram serwera nie działa');
    }

    public function test_tabs_link_to_downloaded_products(): void
    {
        $this->admin()->get('/dropxl')->assertOk()->assertSee('2. Pobrane produkty')->assertSee('/dropxl/produkty', false);
    }

    public function test_stored_products_have_no_supplier_brand_and_panel_confirms_it(): void
    {
        \App\Models\DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        $path = tempnam(sys_get_temp_dir(), 'dxl').'.csv';
        file_put_contents($path, "SKU,Title,Category,Image 1,Stock,B2B price,Webshop price,EAN,Brand,HTML_description\n"
            .'A1,vidaXL Szafka RTV,Meble > Szafki RTV,https://vdxl.im/1.jpg,5,100.00,151.99,8718475000001,vidaXL,'
            .'"<p>Szafka vidaXL. <a href=""https://vdxl.im/gpsr.pdf"">GPSR</a></p>"'."\n");

        app(DropXlCatalogService::class)->processFile($path);
        @unlink($path);

        $p = \App\Models\DropxlProduct::first();
        $this->assertSame('Szafka RTV', $p->title);
        $this->assertNull($p->brand);
        $this->assertSame('<p>Szafka.</p>', $p->description_html);
        $this->assertSame('https://vdxl.im/gpsr.pdf', $p->gpsr_url);

        $this->admin()->get('/dropxl/produkty')->assertOk()->assertSee('żaden pobrany produkt nie zawiera nazwy hurtowni');
    }

    public function test_gpsr_footer_is_small_and_uses_manufacturer_from_panel(): void
    {
        $this->admin()->post('/dropxl/gpsr', ['gpsr_manufacturer' => "Firma X B.V.\nUlica 1, Holandia"])->assertRedirect('/dropxl/produkty');
        $s = DropxlSetting::current();
        $p = new \App\Models\DropxlProduct(['gpsr_url' => 'https://vdxl.im/gpsr.pdf']);
        $html = app(\App\Services\DropXl\DropXlGpsr::class)->footerHtml($p, $s);

        $this->assertStringContainsString('font-size:11px', $html);
        $this->assertStringContainsString('Producent: Firma X B.V.<br>', $html);
        $this->assertStringContainsString('href="https://vdxl.im/gpsr.pdf"', $html);
        $this->assertSame('', app(\App\Services\DropXl\DropXlGpsr::class)->footerHtml(new \App\Models\DropxlProduct(), $s->fill(['gpsr_manufacturer' => null])));
    }
}
