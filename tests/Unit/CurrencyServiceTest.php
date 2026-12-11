<?php

namespace Tests\Unit;

use App\Models\Currency;
use App\Services\CurrencyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyServiceTest extends TestCase
{
    use RefreshDatabase;

    protected CurrencyService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'JPY', 'name' => 'Japanese Yen', 'symbol' => '¥', 'decimal_places' => 0, 'is_active' => true]);
        Currency::create(['code' => 'KWD', 'name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'decimal_places' => 3, 'is_active' => true]);

        $this->service = new CurrencyService;
    }

    public function test_converts_major_units_to_minor_units_without_floating_point_errors(): void
    {
        $this->assertSame(150050, $this->service->toMinorUnits('1500.50', 'INR'));
        $this->assertSame(2599, $this->service->toMinorUnits(25.99, 'USD'));
        $this->assertSame(1500, $this->service->toMinorUnits(1500, 'JPY'));
        $this->assertSame(10125, $this->service->toMinorUnits('10.125', 'KWD'));
        $this->assertSame(10100, $this->service->toMinorUnits('10.1', 'KWD'));
    }

    public function test_validates_currency_decimal_precision(): void
    {
        $this->assertTrue($this->service->hasValidPrecision('1500.50', 'INR'));
        $this->assertFalse($this->service->hasValidPrecision('1500.555', 'INR'));

        $this->assertTrue($this->service->hasValidPrecision('1500', 'JPY'));
        $this->assertFalse($this->service->hasValidPrecision('1500.5', 'JPY'));

        $this->assertTrue($this->service->hasValidPrecision('10.125', 'KWD'));
        $this->assertFalse($this->service->hasValidPrecision('10.1254', 'KWD'));
    }

    public function test_formats_minor_units_to_major_amounts_and_display_metadata(): void
    {
        $this->assertSame('1500.50', $this->service->formatMajorAmount(150050, 'INR'));
        $this->assertSame('1500', $this->service->formatMajorAmount(1500, 'JPY'));
        $this->assertSame('10.125', $this->service->formatMajorAmount(10125, 'KWD'));

        $kwdDisplay = $this->service->formatMinorUnits(10125, 'KWD');
        $this->assertSame([
            'amount_minor' => 10125,
            'amount_cents' => 10125,
            'currency' => 'KWD',
            'symbol' => 'KD',
            'formatted' => 'KD 10.125',
        ], $kwdDisplay);

        $jpyDisplay = $this->service->formatMinorUnits(1500, 'JPY');
        $this->assertSame([
            'amount_minor' => 1500,
            'amount_cents' => 1500,
            'currency' => 'JPY',
            'symbol' => '¥',
            'formatted' => '¥1,500',
        ], $jpyDisplay);
    }
}
