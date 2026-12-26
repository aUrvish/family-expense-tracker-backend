<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Category::firstOrCreate(
            ['slug' => 'groceries'],
            ['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#10B981']
        );

        Category::firstOrCreate(
            ['slug' => 'shopping'],
            ['name' => 'Shopping', 'slug' => 'shopping', 'icon' => 'bag', 'color' => '#8B5CF6']
        );

        Category::firstOrCreate(
            ['slug' => 'food'],
            ['name' => 'Food & Dining', 'slug' => 'food', 'icon' => 'utensils', 'color' => '#F97316']
        );
    }

    public function test_unauthenticated_user_cannot_access_dashboard(): void
    {
        $this->getJson('/api/dashboard')->assertStatus(401);
    }

    public function test_dashboard_requires_family_header(): void
    {
        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/dashboard')
            ->assertStatus(400);
    }

    public function test_dashboard_returns_complete_calculated_data_matching_screens(): void
    {
        $family = Family::create([
            'name' => 'Sharma Parivar',
        ]);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $anitaToken = $anita->createToken('auth_token')->plainTextToken;

        $rakesh = User::create([
            'name' => 'Rakesh',
            'email' => 'rakesh@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($rakesh->id, ['role' => 'member']);

        $dadaji = User::create([
            'name' => 'Dadaji',
            'email' => 'dadaji@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($dadaji->id, ['role' => 'member']);

        $meera = User::create([
            'name' => 'Meera',
            'email' => 'meera@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($meera->id, ['role' => 'member']);

        $groceriesCategory = Category::where('slug', 'groceries')->first();
        $shoppingCategory = Category::where('slug', 'shopping')->first();
        $foodCategory = Category::where('slug', 'food')->first();

        $now = now();
        $today = $now->toDateString();

        // 1. Anita's shared spending (18,400)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $groceriesCategory->id,
            'type' => 'expense',
            'amount' => 1840000,
            'date' => $today,
            'visibility' => 'shared',
            'note' => 'Monthly Provisions',
        ]);

        // 2. Anita's personal spending (4,380)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $shoppingCategory->id,
            'type' => 'expense',
            'amount' => 219900,
            'date' => $today,
            'visibility' => 'personal',
            'note' => 'Shopping',
        ]);

        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $foodCategory->id,
            'type' => 'expense',
            'amount' => 218100,
            'date' => $today,
            'visibility' => 'personal',
            'note' => 'Lunch with friends',
        ]);

        // 3. Rakesh's shared spending (21,200)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $rakesh->id,
            'category_id' => $groceriesCategory->id,
            'type' => 'expense',
            'amount' => 2120000,
            'date' => $today,
            'visibility' => 'shared',
            'note' => 'Groceries & utilities',
        ]);

        // 4. Dadaji's shared spending (5,900)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $dadaji->id,
            'category_id' => $groceriesCategory->id,
            'type' => 'expense',
            'amount' => 590000,
            'date' => $today,
            'visibility' => 'shared',
            'note' => 'Medicines',
        ]);

        // 5. Meera's shared spending (2,900)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $meera->id,
            'category_id' => $foodCategory->id,
            'type' => 'expense',
            'amount' => 290000,
            'date' => $today,
            'visibility' => 'shared',
            'note' => 'Books & Snacks',
        ]);

        // Total shared: 18,400 + 21,200 + 5,900 + 2,900 = 48,400
        // Budget: 65,000 => Remaining: 16,600
        // Anita total spending: 18,400 (household) + 4,380 (personal) = 22,780

        $response = $this->withToken($anitaToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.month', now()->format('F'))
            // Household Card
            ->assertJsonPath('data.household.total_spend', 48400)
            // Personal Card
            ->assertJsonPath('data.personal.total_spend', 4380);

        // Verify Members List: Anita is first with display_name 'You'
        $members = $response->json('data.household.members');
        $this->assertCount(4, $members);
        $this->assertEquals('You', $members[0]['display_name']);
        $this->assertTrue($members[0]['is_current_user']);
        $this->assertEquals(18400, $members[0]['amount']);

        // Verify Recent Household Transactions
        $recentHousehold = $response->json('data.household.recent_transactions');
        $this->assertNotEmpty($recentHousehold);
        $this->assertIsInt($recentHousehold[0]['date']);
        $this->assertEquals(Carbon::parse($today, 'UTC')->timestamp, $recentHousehold[0]['date']);

        // Verify Recent Personal Transactions
        $recentPersonal = $response->json('data.personal.recent_transactions');
        $this->assertCount(2, $recentPersonal);
        $this->assertEquals('Lunch with friends', $recentPersonal[0]['title']);
        $this->assertEquals('Shopping', $recentPersonal[1]['title']);
    }

    public function test_dashboard_hides_other_members_personal_transactions(): void
    {
        $family = Family::create(['name' => 'Sharma Parivar']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $anitaToken = $anita->createToken('auth_token')->plainTextToken;

        $rakesh = User::create([
            'name' => 'Rakesh',
            'email' => 'rakesh@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($rakesh->id, ['role' => 'member']);

        $category = Category::where('slug', 'shopping')->first();

        // Rakesh's personal transaction (Must NEVER be visible to Anita)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $rakesh->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 9999.00,
            'date' => now()->toDateString(),
            'visibility' => 'personal',
            'note' => 'Secret gift',
        ]);

        $response = $this->withToken($anitaToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $response->assertStatus(200);

        // Anita's personal spend is 0, not 9999
        $this->assertEquals(0, $response->json('data.personal.total_spend'));
        $this->assertEmpty($response->json('data.personal.recent_transactions'));
        $this->assertEquals(0, $response->json('data.household.total_spend'));
    }

    public function test_dashboard_supports_month_and_year_parameters(): void
    {
        $family = Family::create(['name' => 'Sharma Parivar']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $anitaToken = $anita->createToken('auth_token')->plainTextToken;

        $category = Category::where('slug', 'groceries')->first();

        // Transaction in October 2026
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 500000,
            'date' => '2026-10-15',
            'visibility' => 'shared',
        ]);

        // Transaction in November 2026
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 800000,
            'date' => '2026-11-05',
            'visibility' => 'shared',
        ]);

        // Query October 2026
        $responseOct = $this->withToken($anitaToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=10&year=2026');

        $responseOct->assertStatus(200)
            ->assertJsonPath('data.month', 'October')
            ->assertJsonPath('data.household.total_spend', 5000);

        // Query November 2026
        $responseNov = $this->withToken($anitaToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=11&year=2026');

        $responseNov->assertStatus(200)
            ->assertJsonPath('data.month', 'November')
            ->assertJsonPath('data.household.total_spend', 8000);
    }

    public function test_dashboard_omits_budget_when_not_set_and_includes_it_when_configured(): void
    {
        $family = Family::create(['name' => 'Sharma Parivar']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita.budget@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $token = $anita->createToken('auth_token')->plainTextToken;

        $category = Category::where('slug', 'groceries')->first();

        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 4826000,
            'date' => now()->toDateString(),
            'visibility' => 'shared',
        ]);

        // 1. No budget configured => household.budget is omitted from response
        $withoutBudget = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $withoutBudget->assertOk()
            ->assertJsonMissingPath('data.household.budget');

        // 2. Budget configured => household.budget is included
        Budget::create([
            'family_id' => $family->id,
            'category_id' => $category->id,
            'amount' => 6500000,
        ]);

        $withBudget = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $withBudget->assertOk()
            ->assertJsonPath('data.household.total_spend', 48260)
            ->assertJsonPath('data.household.budget.total_budget', 65000)
            ->assertJsonPath('data.household.budget.remaining', 16740)
            ->assertJsonPath('data.household.budget.percentage', 74.25)
            ->assertJsonPath('data.household.budget.status', 'on_track');
    }

    public function test_dashboard_calculates_credit_and_debit_totals_for_household_and_personal(): void
    {
        $family = Family::create(['name' => 'Sharma Parivar']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita.debt@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $anitaToken = $anita->createToken('auth_token')->plainTextToken;

        $rakesh = User::create([
            'name' => 'Rakesh',
            'email' => 'rakesh.debt@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($rakesh->id, ['role' => 'member']);

        $today = now()->toDateString();

        // Shared lent (partially settled: 15000 - 2500 = 12500)
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'person_name' => 'Verma Family',
            'type' => 'lent',
            'amount' => 1500000,
            'settled_amount' => 250000,
            'date' => $today,
            'visibility' => 'shared',
            'status' => 'partially_settled',
        ]);

        // Shared borrowed (pending: 4000)
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $rakesh->id,
            'person_name' => 'Gupta Family',
            'type' => 'borrowed',
            'amount' => 400000,
            'settled_amount' => 0,
            'date' => $today,
            'visibility' => 'shared',
            'status' => 'pending',
        ]);

        // Shared settled debt (must be excluded)
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'person_name' => 'Old Settled',
            'type' => 'lent',
            'amount' => 999900,
            'settled_amount' => 999900,
            'date' => $today,
            'visibility' => 'shared',
            'status' => 'settled',
        ]);

        // Anita's personal lent & borrowed
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'person_name' => 'Friend A',
            'type' => 'lent',
            'amount' => 120000,
            'settled_amount' => 0,
            'date' => $today,
            'visibility' => 'personal',
            'status' => 'pending',
        ]);

        // Rakesh's personal debt (must NOT appear in Anita's personal totals)
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $rakesh->id,
            'person_name' => 'Friend B',
            'type' => 'borrowed',
            'amount' => 500000,
            'settled_amount' => 0,
            'date' => $today,
            'visibility' => 'personal',
            'status' => 'pending',
        ]);

        $response = $this->withToken($anitaToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $response->assertOk()
            ->assertJsonPath('data.household.credit_debit.you_will_get', 12500)
            ->assertJsonPath('data.household.credit_debit.you_will_give', 4000)
            ->assertJsonPath('data.personal.credit_debit.you_will_get', 1200)
            ->assertJsonPath('data.personal.credit_debit.you_will_give', 0);
    }

    public function test_dashboard_recent_transactions_include_both_expense_and_income_up_to_ten(): void
    {
        $family = Family::create(['name' => 'Sharma Parivar']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita.recent@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $token = $anita->createToken('auth_token')->plainTextToken;

        $expenseCategory = Category::where('slug', 'groceries')->first();
        $incomeCategory = Category::create([
            'name' => 'Salary',
            'slug' => 'salary-dashboard-test',
            'type' => 'income',
            'icon' => 'briefcase',
            'color' => '#10B981',
        ]);

        // Create 12 shared transactions (mix of expense and income)
        for ($i = 1; $i <= 12; $i++) {
            Transaction::create([
                'family_id' => $family->id,
                'user_id' => $anita->id,
                'category_id' => $i % 2 === 0 ? $incomeCategory->id : $expenseCategory->id,
                'type' => $i % 2 === 0 ? 'income' : 'expense',
                'amount' => $i * 100,
                'date' => now()->subDays(12 - $i)->toDateString(),
                'visibility' => 'shared',
                'note' => "Tx {$i}",
            ]);
        }

        // Create 1 personal income transaction
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $incomeCategory->id,
            'type' => 'income',
            'amount' => 5000,
            'date' => now()->toDateString(),
            'visibility' => 'personal',
            'note' => 'Bonus',
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard');

        $response->assertOk()
            ->assertJsonCount(10, 'data.household.recent_transactions')
            ->assertJsonPath('data.household.recent_transactions.0.type', 'income')
            ->assertJsonPath('data.household.recent_transactions.0.title', 'Tx 12')
            ->assertJsonPath('data.household.recent_transactions.1.type', 'expense')
            ->assertJsonCount(1, 'data.personal.recent_transactions')
            ->assertJsonPath('data.personal.recent_transactions.0.type', 'income');
    }

    public function test_dashboard_includes_income_and_balance_summary_for_new_layout(): void
    {
        $family = Family::create(['name' => 'Kapih Family', 'currency' => 'INR']);
        $user = User::create([
            'name' => 'Urvish Mandaliya',
            'email' => 'urvish@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $expenseCategory = Category::create(['name' => 'Food', 'slug' => 'food', 'type' => 'expense', 'icon' => 'utensils', 'color' => '#EA580C']);
        $incomeCategory = Category::create(['name' => 'Salary', 'slug' => 'salary', 'type' => 'income', 'icon' => 'wallet', 'color' => '#10B981']);

        // Shared income: 45,000.00 across 2 sources
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $incomeCategory->id, 'type' => 'income', 'amount' => 4000000, 'date' => now()->toDateString(), 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $incomeCategory->id, 'type' => 'income', 'amount' => 500000, 'date' => now()->toDateString(), 'visibility' => 'shared']);

        // Shared expense: 18,446.00 -> balance left = 26,554.00 (59.01%)
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $expenseCategory->id, 'type' => 'expense', 'amount' => 1844600, 'date' => now()->toDateString(), 'visibility' => 'shared']);

        // Personal income: 1,000.00, personal expense: 250.00 -> balance = 750.00 (75%)
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $incomeCategory->id, 'type' => 'income', 'amount' => 100000, 'date' => now()->toDateString(), 'visibility' => 'personal']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $expenseCategory->id, 'type' => 'expense', 'amount' => 25000, 'date' => now()->toDateString(), 'visibility' => 'personal']);

        // Personal credit/debit
        Debt::create(['family_id' => $family->id, 'user_id' => $user->id, 'person_name' => 'Rahul', 'type' => 'lent', 'amount' => 50000, 'date' => now()->toDateString(), 'visibility' => 'personal', 'status' => 'pending']);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 18446)
            ->assertJsonPath('data.household.total_income', 45000)
            ->assertJsonPath('data.household.income_sources_count', 2)
            ->assertJsonPath('data.household.balance', 26554)
            ->assertJsonPath('data.household.balance_percentage', 59.01)
            ->assertJsonPath('data.personal.total_spend', 250)
            ->assertJsonPath('data.personal.total_income', 1000)
            ->assertJsonPath('data.personal.income_sources_count', 1)
            ->assertJsonPath('data.personal.balance', 750)
            ->assertJsonPath('data.personal.balance_percentage', 75)
            ->assertJsonPath('data.personal.credit_debit.you_will_get', 500)
            ->assertJsonPath('data.personal.credit_debit.you_will_give', 0);
    }
}
