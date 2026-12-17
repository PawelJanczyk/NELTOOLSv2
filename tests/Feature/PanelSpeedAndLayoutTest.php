<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Models\SyncRun;
use App\Models\SyncSetting;
use App\Services\DropXl\DropXlPricing;
use App\Services\SongmicsQueue;
use App\Services\SongmicsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class PanelSpeedAndLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['admin_authenticated' => true]);
    }

    public function test_songmics_run_now_only_queues_and_never_syncs_in_request(): void
    {
        $svc = Mockery::mock(SongmicsSyncService::class);
        $svc->shouldNotReceive('syncFromUrl');
        $this->app->instance(SongmicsSyncService::class, $svc);

        $this->post('/sync/run')->assertRedirect(route('sync.index'));

        $this->assertNotNull(app(SongmicsQueue::class)->pending());
        $this->get('/sync')->assertOk()->assertSee('Synchronizacja zlecona');
    }

    public function test_queued_songmics_sync_is_run_by_the_server_command_once(): void
    {
        $run = SyncRun::create(['status' => 'completed', 'source_type' => 'url', 'dry_run' => true]);
        $svc = Mockery::mock(SongmicsSyncService::class);
        $svc->shouldReceive('syncFromUrl')->once()->andReturn($run);
        $this->app->instance(SongmicsSyncService::class, $svc);

        app(SongmicsQueue::class)->request();
        $this->artisan('songmics:sync --zlecone')->assertSuccessful();
        $this->artisan('songmics:sync --zlecone')->assertSuccessful(); // nic nie czeka → nic nie robi

        $this->assertNull(app(SongmicsQueue::class)->pending());
    }

    public function test_uploaded_csv_is_queued_with_its_file(): void
    {
        $svc = Mockery::mock(SongmicsSyncService::class);
        $svc->shouldNotReceive('syncFromFile');
        $this->app->instance(SongmicsSyncService::class, $svc);

        $this->post('/sync/upload', ['csv' => UploadedFile::fake()->createWithContent('songmics.csv', "a;b\n1;2\n")])
            ->assertRedirect(route('sync.index'));

        $p = app(SongmicsQueue::class)->pending();
        $this->assertSame('songmics.csv', $p['name']);
        $this->assertFileExists($p['file']);
        @unlink($p['file']);
    }

    public function test_stuck_running_report_is_marked_as_interrupted(): void
    {
        $old = SyncRun::create(['status' => 'running', 'source_type' => 'url', 'dry_run' => true]);
        $old->forceFill(['created_at' => now()->subHours(5)])->save();
        $fresh = SyncRun::create(['status' => 'running', 'source_type' => 'url', 'dry_run' => true]);

        $this->get('/sync')->assertOk();

        $this->assertSame('failed', $old->fresh()->status);
        $this->assertSame('running', $fresh->fresh()->status);
    }

    public function test_navigation_groups_songmics_and_keeps_general_settings_separate(): void
    {
        foreach (['/', '/sync', '/reports', '/prices', '/history', '/settings'] as $url) {
            $this->get($url)->assertOk()->assertSee('Songmics / Vasagle')->assertSee('sgm-tabs', false)->assertSee('Ustawienia Songmics');
        }
        $this->get('/ustawienia')->assertOk()->assertSee('Ustawienia wspólne')->assertSee('Kanały sprzedaży')->assertDontSee('sgm-tabs', false);
    }

    public function test_sales_channels_saved_in_general_settings_survive_songmics_settings_save(): void
    {
        $this->post('/ustawienia/kanaly', ['sales_channels' => 'Sklep online, Google & YouTube'])->assertRedirect(route('settings.general'));
        $this->assertSame('Sklep online, Google & YouTube', SyncSetting::current()->sales_channels);

        $s = SyncSetting::current();
        $this->put('/settings', [
            'csv_url' => 'https://example.com/a.csv', 'supplier_discount_percent' => 10, 'margin_percent' => 30,
            'rounding_mode' => $s->rounding_mode, 'price_mode_existing' => 'report_only', 'promo_drop_threshold' => 10,
            'price_report_threshold' => 5, 'new_product_status' => 'draft', 'max_new_products_per_run' => 5,
            'archive_missing_after_days' => 30, 'schedule_time_1' => '06:00',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Sklep online, Google & YouTube', SyncSetting::current()->sales_channels);
    }

    public function test_every_page_has_link_loading_indicator(): void
    {
        $this->get('/')->assertOk()->assertSee('Otwieram', false); // pasek „Otwieram …” przy kliknięciu w link
    }

    public function test_prices_page_still_shows_title_and_image_after_speedup(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'selected' => true]);
        DropxlSetting::current()->update(['rounding_mode' => 'none']);
        DropxlProduct::create([
            'sku' => 'S1', 'title' => 'Szafka testowa RTV', 'category_path' => 'Meble > Szafki', 'stock' => 10,
            'b2b_price' => 100, 'webshop_price' => 150, 'parcel_or_pallet' => 'parcel', 'packages' => 1,
            'images' => ['https://img.example/s1.jpg'],
        ]);

        $this->get('/dropxl/ceny')->assertOk()->assertSee('Szafka testowa RTV')->assertSee('https://img.example/s1.jpg', false);

        // Szybka ścieżka liczy dokładnie tak samo jak pojedyncza wycena.
        $pricing = app(DropXlPricing::class);
        $item = $pricing->candidates()['items'][0];
        $expected = $pricing->quote(100.0, 150.0, DropxlSetting::current());
        foreach (['price', 'profit_net', 'margin_percent', 'cost_gross'] as $k) {
            $this->assertSame($expected[$k], $item[$k]);
        }
    }
}
