<?php

namespace Tests\Feature;

use App\Models\SyncProduct;
use App\Models\SyncRun;
use App\Models\SyncSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['neltools.admin_email' => 'admin@nelhome.pl', 'neltools.admin_password' => 'test123']);
    }

    private function login(): void
    {
        $this->withSession(['admin_authenticated' => true]);
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertSee('NEL');
    }

    public function test_dashboard_requires_auth(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_login_with_correct_credentials(): void
    {
        $this->post('/login', ['email' => 'admin@nelhome.pl', 'password' => 'test123'])
            ->assertRedirect('/');
        $this->assertTrue(session('admin_authenticated'));
    }

    public function test_login_with_wrong_credentials_fails(): void
    {
        $this->post('/login', ['email' => 'admin@nelhome.pl', 'password' => 'zle'])
            ->assertSessionHasErrors('email');
        $this->assertNull(session('admin_authenticated'));
    }

    public function test_dashboard_shows_dry_run_banner(): void
    {
        config(['neltools.shopify.enable_writes' => false]);
        $this->login();
        $this->get('/')->assertOk()->assertSee('DRY-RUN');
    }

    public function test_settings_page_renders_and_saves(): void
    {
        $this->login();
        $this->get('/settings')->assertOk()->assertSee('marża', false);

        $this->put('/settings', [
            'csv_url' => 'https://emes-eu2.songmics.com/pl/songmics-product-2b.csv',
            'supplier_discount_percent' => 18,
            'margin_percent' => 40,
            'rounding_mode' => 'ending_099',
            'price_mode_existing' => 'report_only',
            'promo_drop_threshold' => 20,
            'price_report_threshold' => 25,
            'new_product_status' => 'draft',
            'max_new_products_per_run' => 0,
            'allow_active_publish' => '0',
            'ai_titles_enabled' => '0',
            'ai_descriptions_enabled' => '0',
            'archive_missing_after_days' => 7,
            'schedule_time_1' => '06:00',
            'update_stock_existing' => '1',
            'add_new_products' => '1',
            'set_stock_zero_for_missing' => '1',
        ])->assertRedirect();

        $s = SyncSetting::current();
        $this->assertSame(40.0, $s->margin_percent);
        $this->assertSame('ending_099', $s->rounding_mode);
    }

    public function test_price_preview_endpoint(): void
    {
        $this->login();
        $this->postJson('/settings/preview-price', [
            'price' => 100, 'discount' => 18, 'margin' => 40, 'rounding' => 'none',
        ])->assertOk()->assertJson(['purchase' => 82, 'shop' => 114.8]);
    }

    public function test_reports_index_and_show(): void
    {
        $this->login();
        $run = SyncRun::create(['source_type' => 'upload', 'status' => 'completed', 'dry_run' => true, 'csv_total' => 2]);
        SyncProduct::create(['sync_run_id' => $run->id, 'sku' => 'TEST1', 'comparison_status' => 'new', 'action' => 'create_draft']);

        $this->get('/reports')->assertOk()->assertSee('#'.$run->id);
        $this->get("/reports/{$run->id}")->assertOk()->assertSee('TEST1');
    }

    public function test_report_status_filter(): void
    {
        $this->login();
        $run = SyncRun::create(['source_type' => 'upload', 'status' => 'completed', 'dry_run' => true]);
        SyncProduct::create(['sync_run_id' => $run->id, 'sku' => 'NEWONE', 'comparison_status' => 'new', 'action' => 'create_draft']);
        SyncProduct::create(['sync_run_id' => $run->id, 'sku' => 'EXISTONE', 'comparison_status' => 'existing', 'action' => 'update_stock']);

        $this->get("/reports/{$run->id}?status=new")->assertOk()->assertSee('NEWONE')->assertDontSee('EXISTONE');
    }

    public function test_report_csv_export(): void
    {
        $this->login();
        $run = SyncRun::create(['source_type' => 'upload', 'status' => 'completed', 'dry_run' => true]);
        SyncProduct::create([
            'sync_run_id' => $run->id, 'sku' => 'EXP1', 'title' => 'Produkt eksport',
            'csv_price' => 100, 'purchase_price' => 82, 'shop_price' => 114.99,
            'comparison_status' => 'new', 'action' => 'create_draft',
        ]);

        $response = $this->get("/reports/{$run->id}/export");
        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $content = $response->streamedContent();
        $this->assertStringContainsString('EXP1', $content);
        $this->assertStringContainsString('114.99', $content);
    }

    public function test_prices_report_page_renders(): void
    {
        $this->withSession(['admin_authenticated' => true]);
        \App\Models\PriceApproval::create([
            'sku' => 'X1', 'status' => 'reported',
            'shopify_product_id' => 'gid://p/1', 'shopify_variant_id' => 'gid://v/1',
            'title' => 'Test', 'old_price' => 100, 'new_price' => 60, 'change_percent' => -40,
        ]);
        $this->get('/prices')->assertOk()->assertSee('Raport zmian cen');
        $this->get('/prices?direction=down')->assertOk()->assertSee('X1');
    }


    public function test_product_history_page_renders(): void
    {
        $this->withSession(['admin_authenticated' => true]);
        // pusty stan — strona działa bez SKU
        $this->get('/history')->assertOk()->assertSee('Historia produktu');
        // z SKU bez danych — komunikat o braku historii
        $this->get('/history?sku=NIEISTNIEJE')->assertOk()->assertSee('Brak historii');
    }

}
