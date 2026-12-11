<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_user_cannot_access_budgets(): void
    {
        $this->getJson('/api/budget')->assertStatus(401);
    }

    public function test_user_cannot_access_budgets_without_family_header(): void
    {
        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/budget')
            ->assertStatus(400);
    }

    public function test_user_can_retrieve_budgets_matching_screen_calculations(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $groceries = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#EAB308']);
        $medical = Category::create(['name' => 'Medical', 'slug' => 'medical', 'icon' => 'plus', 'color' => '#EF4444']);
        $bills = Category::create(['name' => 'Bills & utilities', 'slug' => 'bills-utilities', 'icon' => 'bolt', 'color' => '#10B981']);
        $school = Category::create(['name' => 'School', 'slug' => 'school', 'icon' => 'book', 'color' => '#10B981']);
        $other = Category::create(['name' => 'Other', 'slug' => 'other', 'icon' => 'dots', 'color' => '#10B981']);

        $month = now()->month;
        $year = now()->year;

        // Set budgets matching the design: Total 65,000 (stored in minor units)
        Budget::create(['family_id' => $family->id, 'category_id' => $groceries->id, 'amount' => 1500000]);
        Budget::create(['family_id' => $family->id, 'category_id' => $medical->id, 'amount' => 800000]);
        Budget::create(['family_id' => $family->id, 'category_id' => $bills->id, 'amount' => 1400000]);
        Budget::create(['family_id' => $family->id, 'category_id' => $school->id, 'amount' => 1200000]);
        Budget::create(['family_id' => $family->id, 'category_id' => $other->id, 'amount' => 1600000]);

        $today = now()->toDateString();

        // Create transactions matching the design: Total 48,260 (stored in minor units)
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $groceries->id, 'type' => 'expense', 'amount' => 1480000, 'date' => $today, 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $medical->id, 'type' => 'expense', 'amount' => 840000, 'date' => $today, 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $bills->id, 'type' => 'expense', 'amount' => 1120000, 'date' => $today, 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $school->id, 'type' => 'expense', 'amount' => 960000, 'date' => $today, 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $other->id, 'type' => 'expense', 'amount' => 426000, 'date' => $today, 'visibility' => 'shared']);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson("/api/budget?month={$month}&year={$year}");

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.summary.total_budget', 65000)
            ->assertJsonPath('data.summary.total_spent', 48260)
            ->assertJsonPath('data.summary.remaining_budget', 16740)
            ->assertJsonPath('data.summary.percentage', 74.25)
            ->assertJsonPath('data.summary.status', 'on_track');

        $categories = collect($response->json('data.by_category'));

        // Groceries: 14800 of 15000 (98.67% >= 80% => near_limit)
        $groceriesItem = $categories->firstWhere('category_id', $groceries->id);
        $this->assertEquals(15000, $groceriesItem['budget']);
        $this->assertEquals(14800, $groceriesItem['spent']);
        $this->assertEquals(200, $groceriesItem['remaining']);
        $this->assertEquals('near_limit', $groceriesItem['status']);
        $this->assertEquals(0, $groceriesItem['over_amount']);

        // Medical: 8400 of 8000 (spent > budget => over by 400)
        $medicalItem = $categories->firstWhere('category_id', $medical->id);
        $this->assertEquals(8000, $medicalItem['budget']);
        $this->assertEquals(8400, $medicalItem['spent']);
        $this->assertEquals(0, $medicalItem['remaining']);
        $this->assertEquals('over', $medicalItem['status']);
        $this->assertEquals(400, $medicalItem['over_amount']);

        // Other: 4260 of 16000 (< 80% => on_track)
        $otherItem = $categories->firstWhere('category_id', $other->id);
        $this->assertEquals(16000, $otherItem['budget']);
        $this->assertEquals(4260, $otherItem['spent']);
        $this->assertEquals(11740, $otherItem['remaining']);
        $this->assertEquals('on_track', $otherItem['status']);
    }

    public function test_user_can_save_and_update_category_budget(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $category = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#10B981']);

        // 1. Create budget
        $createResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => 15000,
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.amount', '15000.00');

        $budgetId = $createResponse->json('data.id');

        // 2. Update budget
        $updateResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'id' => $budgetId,
                'category_id' => $category->id,
                'amount' => 18000,
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.amount', '18000.00');

        $this->assertDatabaseHas('budgets', [
            'id' => $budgetId,
            'amount' => 1800000,
        ]);
    }

    public function test_user_can_delete_category_budget(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $category = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#10B981']);

        $budget = Budget::create([
            'family_id' => $family->id,
            'category_id' => $category->id,
            'amount' => 10000,
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/budget/{$budget->id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Budget deleted successfully.');

        $this->assertDatabaseMissing('budgets', ['id' => $budget->id]);
    }

    public function test_budget_with_income_category_is_rejected(): void
    {
        $family = Family::create(['name' => 'Budget Income Reject Family']);

        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita.budget@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $incomeCategory = Category::create([
            'name' => 'Salary',
            'slug' => 'salary-budget-test',
            'type' => 'income',
            'icon' => 'briefcase',
            'color' => '#10B981',
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $incomeCategory->id,
                'amount' => 500,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['category_id']);
    }

    public function test_fixed_budget_applies_across_months_and_recreates_after_soft_delete(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita.fixed@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $category = Category::create(['name' => 'Groceries', 'slug' => 'groceries-fixed', 'icon' => 'cart', 'color' => '#10B981']);

        $saveResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => 10000,
            ]);

        $saveResponse->assertStatus(201);
        $budgetId = $saveResponse->json('data.id');

        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $user->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 250000,
            'date' => '2027-01-15',
            'visibility' => 'shared',
        ]);

        // Querying another month uses the same fixed budget against that month's expenses
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=1&year=2027')
            ->assertOk()
            ->assertJsonPath('data.summary.total_budget', 10000)
            ->assertJsonPath('data.summary.total_spent', 2500)
            ->assertJsonPath('data.summary.remaining_budget', 7500);

        // Delete then save again for same category
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/budget/{$budgetId}")
            ->assertOk();

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => 12000,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.amount', '12000.00');

        $this->assertDatabaseHas('budgets', [
            'family_id' => $family->id,
            'category_id' => $category->id,
            'amount' => 1200000,
        ]);
    }
}
