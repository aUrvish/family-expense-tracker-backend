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

    public function test_jpy_budget_creation_update_and_kwd_budget_summary(): void
    {
        $category = Category::create(['name' => 'Food', 'slug' => 'food-budget', 'type' => 'expense', 'icon' => 'cart', 'color' => '#10B981']);

        // JPY budget create & update (0 decimals)
        $jpyFamily = Family::create(['name' => 'JPY Budget Family', 'currency' => 'JPY']);
        $jpyUser = User::create(['name' => 'Jiro', 'email' => 'jiro@example.com', 'password' => 'secret123']);
        $jpyFamily->users()->attach($jpyUser->id, ['role' => 'owner']);
        $jpyToken = $jpyUser->createToken('auth_token')->plainTextToken;

        $createRes = $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => 5000,
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.amount', '5000')
            ->assertJsonPath('data.display.amount_minor', 5000);

        $budgetId = $createRes->json('data.id');

        $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/budget/save', [
                'id' => $budgetId,
                'category_id' => $category->id,
                'amount' => 7500,
            ])
            ->assertOk()
            ->assertJsonPath('data.amount', '7500');

        $this->assertDatabaseHas('budgets', ['id' => $budgetId, 'amount' => 7500]);

        // KWD budget summary (3 decimals)
        auth()->forgetGuards();
        $kwdFamily = Family::create(['name' => 'KWD Budget Family', 'currency' => 'KWD']);
        $kwdUser = User::create(['name' => 'Tariq', 'email' => 'tariq@example.com', 'password' => 'secret123']);
        $kwdFamily->users()->attach($kwdUser->id, ['role' => 'owner']);
        $kwdToken = $kwdUser->createToken('auth_token')->plainTextToken;

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => 100.500,
            ])
            ->assertStatus(201);

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/transaction/save', [
                'type' => 'expense',
                'category_id' => $category->id,
                'amount' => 25.125,
                'date' => now()->toDateString(),
            ])
            ->assertStatus(201);

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->getJson('/api/budget')
            ->assertOk()
            ->assertJsonPath('data.currency', 'KWD')
            ->assertJsonPath('data.summary.total_budget', 100.5)
            ->assertJsonPath('data.summary.total_spent', 25.125)
            ->assertJsonPath('data.summary.remaining_budget', 75.375)
            ->assertJsonPath('data.summary.display.remaining_budget.amount_minor', 75375);
    }

    public function test_jpy_and_kwd_debt_partial_settlements_preserve_precision(): void
    {
        Category::create(['name' => 'Others', 'slug' => 'others', 'type' => 'expense', 'icon' => 'dots', 'color' => '#6B7280']);

        // JPY debt partial settlement (0 decimals)
        $jpyFamily = Family::create(['name' => 'JPY Debt Family', 'currency' => 'JPY']);
        $jpyUser = User::create(['name' => 'Kenji', 'email' => 'kenji@example.com', 'password' => 'secret123']);
        $jpyFamily->users()->attach($jpyUser->id, ['role' => 'owner']);
        $jpyToken = $jpyUser->createToken('auth_token')->plainTextToken;

        $jpyDebt = $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Sora',
                'type' => 'lent',
                'amount' => 3000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson("/api/debt/{$jpyDebt}/settle", ['amount' => 1200])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_settled')
            ->assertJsonPath('data.settled_amount', 1200)
            ->assertJsonPath('data.remaining_amount', 1800)
            ->assertJsonPath('data.display.remaining.amount_minor', 1800);

        // KWD multiple partial settlements (3 decimals)
        auth()->forgetGuards();
        $kwdFamily = Family::create(['name' => 'KWD Debt Family', 'currency' => 'KWD']);
        $kwdUser = User::create(['name' => 'Nadia', 'email' => 'nadia@example.com', 'password' => 'secret123']);
        $kwdFamily->users()->attach($kwdUser->id, ['role' => 'owner']);
        $kwdToken = $kwdUser->createToken('auth_token')->plainTextToken;

        $kwdDebt = $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Omar',
                'type' => 'borrowed',
                'amount' => 50.750,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson("/api/debt/{$kwdDebt}/settle", ['amount' => 10.125])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_settled')
            ->assertJsonPath('data.settled_amount', 10.125)
            ->assertJsonPath('data.remaining_amount', 40.625);

        $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson("/api/debt/{$kwdDebt}/settle", ['amount' => 20.500])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_settled')
            ->assertJsonPath('data.settled_amount', 30.625)
            ->assertJsonPath('data.remaining_amount', 20.125)
            ->assertJsonPath('data.display.remaining.amount_minor', 20125);
    }

    public function test_kwd_recurring_transaction_and_jpy_kwd_csv_export(): void
    {
        $category = Category::create(['name' => 'Utilities', 'slug' => 'utilities-reg', 'type' => 'expense', 'icon' => 'bolt', 'color' => '#10B981']);

        // KWD recurring transaction generation + CSV export
        $kwdFamily = Family::create(['name' => 'KWD Recurring Family', 'currency' => 'KWD']);
        $kwdUser = User::create(['name' => 'Zaid', 'email' => 'zaid@example.com', 'password' => 'secret123']);
        $kwdFamily->users()->attach($kwdUser->id, ['role' => 'owner']);
        $kwdToken = $kwdUser->createToken('auth_token')->plainTextToken;

        $today = now()->toDateString();

        $recurringRes = $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->postJson('/api/recurring-transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => 12.375,
                'frequency' => 'monthly',
                'interval' => 1,
                'start_date' => $today,
                'note' => 'Fiber Internet',
            ]);

        $recurringRes->assertStatus(201)
            ->assertJsonPath('data.amount', '12.375')
            ->assertJsonPath('data.display.amount_minor', 12375);

        $recurringId = $recurringRes->json('data.id');
        $this->assertDatabaseHas('transactions', [
            'recurring_transaction_id' => $recurringId,
            'amount' => 12375,
        ]);

        $kwdCsv = $this->withToken($kwdToken)
            ->withHeader('X-Family-Id', $kwdFamily->id)
            ->get('/api/reports/export?month='.now()->month.'&year='.now()->year)
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('12.375', $kwdCsv);
        $this->assertStringContainsString('KD 12.375', $kwdCsv);

        // JPY CSV export
        auth()->forgetGuards();
        $jpyFamily = Family::create(['name' => 'JPY Export Family', 'currency' => 'JPY']);
        $jpyUser = User::create(['name' => 'Hana', 'email' => 'hana@example.com', 'password' => 'secret123']);
        $jpyFamily->users()->attach($jpyUser->id, ['role' => 'owner']);
        $jpyToken = $jpyUser->createToken('auth_token')->plainTextToken;

        $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => 2450,
                'date' => $today,
                'note' => 'Train Pass',
            ])
            ->assertStatus(201);

        $jpyCsv = $this->withToken($jpyToken)
            ->withHeader('X-Family-Id', $jpyFamily->id)
            ->get('/api/reports/export?month='.now()->month.'&year='.now()->year)
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('2450', $jpyCsv);
        $this->assertStringContainsString('¥2,450', $jpyCsv);
    }
}
