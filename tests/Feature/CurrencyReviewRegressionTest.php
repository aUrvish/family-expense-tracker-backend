<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'JPY', 'name' => 'Japanese Yen', 'symbol' => '¥', 'decimal_places' => 0, 'is_active' => true]);
        Currency::create(['code' => 'KWD', 'name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'decimal_places' => 3, 'is_active' => true]);
    }

    public function test_minor_unit_storage_and_major_unit_responses_for_inr_jpy_and_kwd(): void
    {
        $category = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'type' => 'expense', 'icon' => 'cart', 'color' => '#10B981']);

        // 1. INR (2 decimals): 1500.50 -> stored as 150050
        $inrFamily = Family::create(['name' => 'INR Family', 'currency' => 'INR']);
        $inrUser = User::create(['name' => 'INR User', 'email' => 'inr@example.com', 'password' => 'secret123']);
        $inrFamily->users()->attach($inrUser->id, ['role' => 'owner']);
        $inrToken = $inrUser->createToken('auth_token')->plainTextToken;

        $this->withToken($inrToken)
            ->withHeader('X-Family-Id', $inrFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'amount' => 1500.50,
                'category_id' => $category->id,
                'date' => '2026-12-01',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.amount', '1500.50')
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.display.amount_cents', 150050);

        $this->assertDatabaseHas('transactions', ['family_id' => $inrFamily->id, 'amount' => 150050]);

        // 2. JPY (0 decimals): 1500 -> stored as 1500; 1500.5 rejected (422)
        auth()->forgetGuards();
        $jpyFamily = Family::create(['name' => 'JPY Family', 'currency' => 'JPY']);
        $jpyUser = User::create(['name' => 'JPY User', 'email' => 'jpy@example.com', 'password' => 'secret123']);
        $jpyFamily->users()->attach($jpyUser->id, ['role' => 'owner']);
        $jpyToken = $jpyUser->createToken('auth_token')->plainTextToken;

        $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'amount' => 1500.5,
                'category_id' => $category->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'amount' => 1500,
                'category_id' => $category->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.amount', '1500')
            ->assertJsonPath('data.display.amount_cents', 1500)
            ->assertJsonPath('data.display.formatted', '¥1,500');

        $this->assertDatabaseHas('transactions', ['family_id' => $jpyFamily->id, 'amount' => 1500]);

        // 3. KWD (3 decimals): 10.125 -> stored as 10125; 10.1255 rejected (422)
        auth()->forgetGuards();
        $kwdFamily = Family::create(['name' => 'KWD Family', 'currency' => 'KWD']);
        $kwdUser = User::create(['name' => 'KWD User', 'email' => 'kwd@example.com', 'password' => 'secret123']);
        $kwdFamily->users()->attach($kwdUser->id, ['role' => 'owner']);
        $kwdToken = $kwdUser->createToken('auth_token')->plainTextToken;

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'amount' => 10.1255,
                'category_id' => $category->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'amount' => 10.125,
                'category_id' => $category->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.amount', '10.125')
            ->assertJsonPath('data.display.amount_cents', 10125)
            ->assertJsonPath('data.display.formatted', 'KD 10.125');

        $this->assertDatabaseHas('transactions', ['family_id' => $kwdFamily->id, 'amount' => 10125]);
    }
}
