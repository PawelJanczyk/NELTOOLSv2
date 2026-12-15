<?php

namespace Tests\Unit;

use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlPricing;
use App\Services\PriceCalculator;
use PHPUnit\Framework\TestCase;

class DropXlPricingTest extends TestCase
{
    private function settings(array $attrs = []): DropxlSetting
    {
        $s = new DropxlSetting();
        $s->forceFill(array_merge([
            'vat_percent' => 23, 'price_mode' => 'markup_b2b', 'markup_percent' => 40,
            'webshop_correction_percent' => 0, 'rounding_mode' => 'none', 'min_profit_pln' => 0,
        ], $attrs));

        return $s;
    }

    public function test_markup_on_b2b_net_plus_vat(): void
    {
        $q = (new DropXlPricing(new PriceCalculator()))->quote(100.0, 151.99, $this->settings());

        $this->assertSame(123.0, $q['cost_gross']);
        $this->assertSame(172.2, $q['price']);          // 100 × 1,23 × 1,40
        $this->assertSame(40.0, $q['profit_net']);       // 172,20 / 1,23 − 100
        $this->assertSame(28.6, $q['margin_percent']);   // narzut 40% ≠ marża
    }

    public function test_rounding_and_category_markup_override(): void
    {
        $q = (new DropXlPricing(new PriceCalculator()))->quote(100.0, null, $this->settings(['rounding_mode' => 'ending_099']), 50.0);

        $this->assertSame(184.99, $q['price']);          // 100 × 1,23 × 1,5 = 184,50 → 184,99
        $this->assertSame(50.0, $q['markup_used']);
    }

    public function test_correction_vs_webshop_price(): void
    {
        $q = (new DropXlPricing(new PriceCalculator()))->quote(100.0, 200.0, $this->settings(['price_mode' => 'vs_webshop', 'webshop_correction_percent' => -10]));

        $this->assertSame(180.0, $q['price']);
        $this->assertNull($q['markup_used']);
    }

    public function test_vs_webshop_falls_back_to_markup_without_webshop_price(): void
    {
        $q = (new DropXlPricing(new PriceCalculator()))->quote(100.0, null, $this->settings(['price_mode' => 'vs_webshop']));

        $this->assertSame(172.2, $q['price']);
    }

    public function test_most_specific_category_markup_wins(): void
    {
        $pricing = new DropXlPricing(new PriceCalculator());
        $overrides = ['Meble' => 30.0, 'Meble > Szafki RTV' => 55.0];

        $this->assertSame(55.0, $pricing->markupForPath('Meble > Szafki RTV', $overrides));
        $this->assertSame(55.0, $pricing->markupForPath('Meble > Szafki RTV > Inne', $overrides));
        $this->assertSame(30.0, $pricing->markupForPath('Meble > Sofy', $overrides));
        $this->assertNull($pricing->markupForPath('Dom i ogród > Dekoracje', $overrides));
        $this->assertNull($pricing->markupForPath('Meblex', $overrides));
    }
}
