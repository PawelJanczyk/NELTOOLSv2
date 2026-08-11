<?php

namespace Tests\Unit;

use App\Services\PriceCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PriceCalculatorTest extends TestCase
{
    private PriceCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new PriceCalculator();
    }

    public function test_brief_example_price_100_discount_18_margin_40(): void
    {
        // Przykład wprost z briefu: 100 zł, rabat 18% → 82 zł, marża 40% → 114.80 zł
        $this->assertSame(82.00, $this->calc->purchasePrice(100.00, 18.0));
        $this->assertSame(114.80, $this->calc->shopPrice(100.00, 18.0, 40.0, 'none'));
    }

    public function test_rounding_none(): void
    {
        $this->assertSame(114.80, $this->calc->applyRounding(114.80, 'none'));
        $this->assertSame(114.8, $this->calc->applyRounding(114.799, 'none'));
    }

    public function test_rounding_full_pln(): void
    {
        $this->assertSame(115.0, $this->calc->applyRounding(114.80, 'full_pln'));
        $this->assertSame(114.0, $this->calc->applyRounding(114.00, 'full_pln'));
        $this->assertSame(115.0, $this->calc->applyRounding(114.01, 'full_pln'));
    }

    public function test_rounding_ending_099(): void
    {
        $this->assertSame(114.99, $this->calc->applyRounding(114.80, 'ending_099'));
        $this->assertSame(114.99, $this->calc->applyRounding(114.99, 'ending_099'));
        $this->assertSame(115.99, $this->calc->applyRounding(115.00, 'ending_099'));
        $this->assertSame(0.99, $this->calc->applyRounding(0.50, 'ending_099'));
    }

    public function test_rounding_ending_499(): void
    {
        $this->assertSame(114.99, $this->calc->applyRounding(112.30, 'ending_499'));
        $this->assertSame(119.99, $this->calc->applyRounding(115.00, 'ending_499'));
        $this->assertSame(114.99, $this->calc->applyRounding(114.99, 'ending_499'));
        $this->assertSame(124.99, $this->calc->applyRounding(120.00, 'ending_499'));
    }

    public function test_rounding_ending_999(): void
    {
        $this->assertSame(119.99, $this->calc->applyRounding(112.30, 'ending_999'));
        $this->assertSame(119.99, $this->calc->applyRounding(119.99, 'ending_999'));
        $this->assertSame(129.99, $this->calc->applyRounding(120.00, 'ending_999'));
    }

    public function test_shop_price_with_rounding_modes(): void
    {
        // 223.99 × 0.82 = 183.67 (zakup); ×1.3 = 238.77
        $this->assertSame(183.67, $this->calc->purchasePrice(223.99, 18.0));
        $this->assertSame(238.77, $this->calc->shopPrice(223.99, 18.0, 30.0, 'none'));
        $this->assertSame(238.99, $this->calc->shopPrice(223.99, 18.0, 30.0, 'ending_099'));
        $this->assertSame(239.99, $this->calc->shopPrice(223.99, 18.0, 30.0, 'ending_499'));
        $this->assertSame(239.99, $this->calc->shopPrice(223.99, 18.0, 30.0, 'ending_999'));
        $this->assertSame(239.0, $this->calc->shopPrice(223.99, 18.0, 30.0, 'full_pln'));
    }

    public function test_zero_margin_and_zero_discount(): void
    {
        $this->assertSame(100.00, $this->calc->shopPrice(100.00, 0.0, 0.0, 'none'));
    }

    public function test_invalid_discount_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->calc->purchasePrice(100.00, 101.0);
    }

    public function test_invalid_rounding_mode_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->calc->applyRounding(100.00, 'banana');
    }
}
