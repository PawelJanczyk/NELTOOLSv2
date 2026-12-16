<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DropXlPricesTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, array $attrs = []): void
    {
        DropxlProduct::create(array_merge([
            'sku' => $sku, 'title' => "Produkt {$sku}", 'category_path' => 'Meble > Szafki RTV',
            'stock' => 10, 'b2b_price' => 100, 'webshop_price' => 151.99, 'parcel_or_pallet' => 'parcel',
            'packages' => 1, 'images' => ['https://vdxl.im/1.jpg'],
        ], $attrs));
    }

    public function test_filters_and_reports_why_products_were_excluded(): void
    {
        DropxlSetting::current()->update([
            'rounding_mode' => 'none', 'min_stock' => 3, 'exclude_pallet' => true, 'max_packages' => 2,
            'max_price' => 500, 'min_profit_pln' => 30, 'max_per_category' => 2,
        ]);
        $this->product('OK1', ['stock' => 50]);
        $this->product('OK2', ['stock' => 40]);
        $this->product('LIMIT', ['stock' => 5]);            // trzeci w kategorii → limit
        $this->product('LOWSTOCK', ['stock' => 2]);
        $this->product('PALLET', ['parcel_or_pallet' => 'pallet']);
        $this->product('PKG', ['packages' => 3]);
        $this->product('EXPENSIVE', ['b2b_price' => 1000]);
        $this->product('CHEAP', ['b2b_price' => 20]);       // zarobek 8 zł < 30 zł

        $r = app(DropXlPricing::class)->candidates();

        $this->assertSame(8, $r['total']);
        $this->assertEqualsCanonicalizing(['OK1', 'OK2'], array_column($r['items'], 'sku'));
        $this->assertSame(1, $r['excluded']['category_limit']);
        $this->assertSame(1, $r['excluded']['stock']);
        $this->assertSame(1, $r['excluded']['pallet']);
        $this->assertSame(1, $r['excluded']['packages']);
        $this->assertSame(1, $r['excluded']['price_range']);
        $this->assertSame(1, $r['excluded']['min_profit']);
    }

    public function test_category_markup_override_is_applied(): void
    {
        DropxlSetting::current()->update(['rounding_mode' => 'none', 'markup_percent' => 40]);
        DropxlCategory::create(['path' => 'Meble > Szafki RTV', 'parent_path' => 'Meble', 'name' => 'Szafki RTV', 'level' => 2, 'selected' => true, 'markup_percent' => 50]);
        $this->product('A');

        $r = app(DropXlPricing::class)->candidates();

        $this->assertSame(184.5, $r['items'][0]['price']);
    }

    public function test_prices_page_renders_and_saves_settings(): void
    {
        $cat = DropxlCategory::create(['path' => 'Meble > Szafki RTV', 'parent_path' => 'Meble', 'name' => 'Szafki RTV', 'level' => 2, 'selected' => true]);
        $this->product('A');

        $this->withSession(['admin_authenticated' => true])->get('/dropxl/ceny')
            ->assertOk()->assertSee('Produkt A')->assertSee('Szafki RTV');

        $this->withSession(['admin_authenticated' => true])->post('/dropxl/ceny', [
            'price_mode' => 'markup_b2b', 'vat_percent' => 23, 'markup_percent' => 35,
            'webshop_correction_percent' => 0, 'rounding_mode' => 'ending_099', 'min_profit_pln' => 10,
            'min_stock' => 5, 'max_per_category' => '', 'category_markup' => [$cat->id => '45'],
        ])->assertRedirect('/dropxl/ceny');

        $s = DropxlSetting::current();
        $this->assertSame(35.0, $s->markup_percent);
        $this->assertSame(5, $s->min_stock);
        $this->assertFalse($s->exclude_pallet);   // pole niezaznaczone
        $this->assertNull($s->max_per_category);
        $this->assertSame(45.0, $cat->fresh()->markup_percent);
    }

    public function test_prices_page_requires_login(): void
    {
        $this->get('/dropxl/ceny')->assertRedirect('/login');
    }

    public function test_products_page_shows_grid_with_full_data_and_safe_html(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->product(sprintf('P%02d', $i), ['stock' => 100 - $i]);
        }
        DropxlProduct::where('sku', 'P01')->update(['description_html' => '<p>Dobry opis</p><script>alert(1)</script>']);

        $res = $this->withSession(['admin_authenticated' => true])->get('/dropxl/produkty')->assertOk();
        $res->assertSee('Produkt P01')->assertSee('Produkt P10');
        $res->assertSee('Dobry opis', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->assertSame(min(100, DropxlProduct::count()), $res->viewData('products')->count());
    }

    public function test_products_page_per_page_selector_is_remembered(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->product(sprintf('Q%03d', $i), ['stock' => 5]);
        }
        $this->withSession(['admin_authenticated' => true]);

        $this->assertSame(100, $this->get('/dropxl/produkty')->viewData('products')->count());
        $this->assertSame(48, $this->get('/dropxl/produkty?na_stronie=48')->viewData('products')->count());
        $this->assertSame(48, $this->get('/dropxl/produkty')->viewData('products')->count());
        $this->assertSame(120, $this->get('/dropxl/produkty?na_stronie=200')->viewData('products')->count());
        $this->assertSame(120, $this->get('/dropxl/produkty?na_stronie=999')->viewData('products')->count());
    }
}
