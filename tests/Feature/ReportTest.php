<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_user_cannot_access_reports(): void
    {
        $this->getJson('/api/reports')->assertStatus(401);
    }

    public function test_user_cannot_access_reports_without_family_header(): void
    {
        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/reports')
            ->assertStatus(400);
    }

    public function test_user_can_retrieve_reports_matching_screen_analytics(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $token = $anita->createToken('auth_token')->plainTextToken;

        $groceries = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#10B981']);
        $bills = Category::create(['name' => 'Bills & utilities', 'slug' => 'bills-utilities', 'icon' => 'bolt', 'color' => '#3B82F6']);
        $school = Category::create(['name' => 'School', 'slug' => 'school', 'icon' => 'book', 'color' => '#F59E0B']);
        $medical = Category::create(['name' => 'Medical', 'slug' => 'medical', 'icon' => 'plus', 'color' => '#EF4444']);
        $other = Category::create(['name' => 'Other', 'slug' => 'other', 'icon' => 'dots', 'color' => '#6B7280']);

        // Previous month: October 2026 (Spend 51,360)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $groceries->id,
            'type' => 'expense',
            'amount' => 5136000,
            'date' => '2026-10-15',
            'visibility' => 'shared',
        ]);

        // Current month: November 2026 (Total spend 48,260 => 3,100 less than October)
        // Week 1 (Day 1-7): 10,500
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $groceries->id, 'type' => 'expense', 'amount' => 1050000, 'date' => '2026-11-04', 'visibility' => 'shared']);
        // Week 2 (Day 8-14): 16,200
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $bills->id, 'type' => 'expense', 'amount' => 1120000, 'date' => '2026-11-10', 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $groceries->id, 'type' => 'expense', 'amount' => 430000, 'date' => '2026-11-12', 'visibility' => 'shared']);
        // Week 3 (Day 15-21): 9,600
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $school->id, 'type' => 'expense', 'amount' => 960000, 'date' => '2026-11-18', 'visibility' => 'shared']);
        // Week 4 (Day 22-30): 11,960
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $medical->id, 'type' => 'expense', 'amount' => 840000, 'date' => '2026-11-25', 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $anita->id, 'category_id' => $other->id, 'type' => 'expense', 'amount' => 426000, 'date' => '2026-11-28', 'visibility' => 'shared']);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=11&year=2026&scope=household');

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.month', 'November')
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.scope', 'household')
            ->assertJsonPath('data.total_spend', 48260)
            ->assertJsonPath('data.comparison.previous_month', 'October')
            ->assertJsonPath('data.comparison.previous_total', 51360);

        // Weekly breakdown (4 weeks)
        $weeks = $response->json('data.weekly_breakdown');
        $this->assertCount(4, $weeks);
        $this->assertEquals('Week 1', $weeks[0]['label']);
        $this->assertEquals(21.76, $weeks[0]['percentage']);
        $this->assertEquals('Week 2', $weeks[1]['label']);
        $this->assertEquals(32.12, $weeks[1]['percentage']);

        // Category breakdown (sorted descending)
        $categories = $response->json('data.by_category');
        $this->assertNotEmpty($categories);
        $this->assertEquals('Groceries', $categories[0]['name']);
        $this->assertEquals(14800, $categories[0]['amount']);
    }

    public function test_user_can_retrieve_personal_report(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $token = $anita->createToken('auth_token')->plainTextToken;

        $rakesh = User::create([
            'name' => 'Rakesh',
            'email' => 'rakesh@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($rakesh->id, ['role' => 'member']);

        $category = Category::create(['name' => 'Groceries', 'slug' => 'groceries', 'icon' => 'cart', 'color' => '#10B981']);

        // Anita's personal expense
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 300000,
            'date' => '2026-11-05',
            'visibility' => 'personal',
        ]);

        // Rakesh's expense (should NOT be included in Anita's personal report)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $rakesh->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 700000,
            'date' => '2026-11-05',
            'visibility' => 'personal',
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=11&year=2026&scope=personal');

        $response->assertStatus(200)
            ->assertJsonPath('data.scope', 'personal')
            ->assertJsonPath('data.total_spend', 3000);
    }

    public function test_user_can_export_report_csv(): void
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

        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $user->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 125000,
            'date' => '2026-11-10',
            'visibility' => 'shared',
            'note' => 'Weekly milk & veg',
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->get('/api/reports/export?month=11&year=2026');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment; filename="report-November-2026.csv"', $response->headers->get('content-disposition'));

        $content = $response->streamedContent();
        $this->assertStringContainsString('Weekly milk & veg', $content);
        $this->assertStringContainsString('1250', $content);
    }

    public function test_user_can_filter_report_categories_by_week(): void
    {
        $family = Family::create(['name' => 'Sharma Household']);
        $user = User::create([
            'name' => 'Anita',
            'email' => 'anita.week@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $food = Category::create(['name' => 'Food', 'slug' => 'food-week', 'icon' => 'utensils', 'color' => '#FB923C']);
        $bills = Category::create(['name' => 'Bills', 'slug' => 'bills-week', 'icon' => 'bolt', 'color' => '#10B981']);

        // Week 2 expense (Food 100)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $user->id,
            'category_id' => $food->id,
            'type' => 'expense',
            'amount' => 10000,
            'date' => '2026-12-10',
            'visibility' => 'personal',
        ]);

        // Week 1 expense (Bills 300)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $user->id,
            'category_id' => $bills->id,
            'type' => 'expense',
            'amount' => 30000,
            'date' => '2026-12-03',
            'visibility' => 'personal',
        ]);

        // Filter Week 2 -> only Food 100 (100%), month total_spend stays 400
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=personal&week=2')
            ->assertOk()
            ->assertJsonPath('data.total_spend', 400)
            ->assertJsonCount(1, 'data.by_category')
            ->assertJsonPath('data.by_category.0.name', 'Food')
            ->assertJsonPath('data.by_category.0.amount', 100)
            ->assertJsonPath('data.by_category.0.percentage', 100);

        // Filter Week 4 (no expenses) -> empty by_category
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=personal&week=4')
            ->assertOk()
            ->assertJsonPath('data.total_spend', 400)
            ->assertJsonCount(0, 'data.by_category');

        // Invalid week -> 422
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&week=5')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['week']);
    }

    public function test_personal_report_supports_visibility_filter_and_breakdown(): void
    {
        $family = Family::create(['name' => 'Sharma Household', 'currency' => 'INR']);

        $anita = User::create([
            'name' => 'Anita',
            'email' => 'anita@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $token = $anita->createToken('auth_token')->plainTextToken;

        $shopping = Category::create(['name' => 'Shopping', 'slug' => 'shopping', 'icon' => 'bag', 'color' => '#0F766E']);
        $gifts = Category::create(['name' => 'Gifts', 'slug' => 'gifts', 'icon' => 'gift', 'color' => '#A21CAF']);
        $food = Category::create(['name' => 'Food', 'slug' => 'food', 'icon' => 'utensils', 'color' => '#EA580C']);

        // Visible to family: 100.00 (Week 2)
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $food->id,
            'type' => 'expense',
            'amount' => 10000,
            'date' => '2026-12-10',
            'visibility' => 'shared',
        ]);

        // Hidden from family: 300.00 (Week 2) + 550.00 (Week 3) = 850.00
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $gifts->id,
            'type' => 'expense',
            'amount' => 30000,
            'date' => '2026-12-11',
            'visibility' => 'personal',
        ]);
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $anita->id,
            'category_id' => $shopping->id,
            'type' => 'expense',
            'amount' => 55000,
            'date' => '2026-12-16',
            'visibility' => 'personal',
        ]);

        // All personal (default) -> 950.00 total with visibility_breakdown (100 visible, 850 hidden)
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=personal')
            ->assertOk()
            ->assertJsonPath('data.scope', 'personal')
            ->assertJsonPath('data.visibility', 'all')
            ->assertJsonPath('data.total_spend', 950)
            ->assertJsonPath('data.visibility_breakdown.visible.amount', 100)
            ->assertJsonPath('data.visibility_breakdown.hidden.amount', 850)
            ->assertJsonCount(3, 'data.by_category');

        // Hidden from family -> 850.00 total, 2 categories (Shopping, Gifts), no visibility_breakdown
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=personal&visibility=personal')
            ->assertOk()
            ->assertJsonPath('data.scope', 'personal')
            ->assertJsonPath('data.visibility', 'personal')
            ->assertJsonPath('data.total_spend', 850)
            ->assertJsonMissingPath('data.visibility_breakdown')
            ->assertJsonCount(2, 'data.by_category')
            ->assertJsonPath('data.by_category.0.name', 'Shopping')
            ->assertJsonPath('data.by_category.1.name', 'Gifts');

        // Household -> unchanged (no visibility or visibility_breakdown)
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=household')
            ->assertOk()
            ->assertJsonPath('data.scope', 'household')
            ->assertJsonPath('data.total_spend', 100)
            ->assertJsonMissingPath('data.visibility')
            ->assertJsonMissingPath('data.visibility_breakdown');
    }

    public function test_v2_reports_returns_spending_and_income_analytics_for_household_and_personal(): void
    {
        $family = Family::create(['name' => 'Kapih Family', 'currency' => 'INR']);

        $urvish = User::create(['name' => 'Urvish', 'email' => 'urvish@example.com', 'password' => 'secret123']);
        $ashish = User::create(['name' => 'Ashish', 'email' => 'ashish@example.com', 'password' => 'secret123']);
        $family->users()->attach($urvish->id, ['role' => 'owner']);
        $family->users()->attach($ashish->id, ['role' => 'member']);
        $token = $urvish->createToken('auth_token')->plainTextToken;

        $rent = Category::create(['name' => 'Rent', 'slug' => 'rent', 'type' => 'expense', 'color' => '#64748B']);
        $bills = Category::create(['name' => 'Bills', 'slug' => 'bills', 'type' => 'expense', 'color' => '#3B82F6']);
        $salary = Category::create(['name' => 'Salary', 'slug' => 'salary', 'type' => 'income', 'color' => '#10B981']);
        $rental = Category::create(['name' => 'Rental', 'slug' => 'rental', 'type' => 'income', 'color' => '#F59E0B']);

        // Shared income: 45,000 (Urvish 42,000 + Ashish 3,000) across 2 entries
        Transaction::create(['family_id' => $family->id, 'user_id' => $urvish->id, 'category_id' => $salary->id, 'type' => 'income', 'amount' => 4200000, 'date' => '2026-12-05', 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $ashish->id, 'category_id' => $rental->id, 'type' => 'income', 'amount' => 300000, 'date' => '2026-12-10', 'visibility' => 'shared']);

        // Shared expenses: 20,000 (Urvish 7,000 Bills + Ashish 13,000 Rent)
        Transaction::create(['family_id' => $family->id, 'user_id' => $urvish->id, 'category_id' => $bills->id, 'type' => 'expense', 'amount' => 700000, 'date' => '2026-12-08', 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $ashish->id, 'category_id' => $rent->id, 'type' => 'expense', 'amount' => 1300000, 'date' => '2026-12-12', 'visibility' => 'shared']);

        // Personal expense for Urvish (must not affect household)
        Transaction::create(['family_id' => $family->id, 'user_id' => $urvish->id, 'category_id' => $bills->id, 'type' => 'expense', 'amount' => 50000, 'date' => '2026-12-15', 'visibility' => 'personal']);

        // 1. Household Spending (type=expense)
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=household&type=expense')
            ->assertOk()
            ->assertJsonPath('data.scope', 'household')
            ->assertJsonPath('data.type', 'expense')
            ->assertJsonPath('data.summary.total_income', 45000)
            ->assertJsonPath('data.summary.total_spend', 20000)
            ->assertJsonPath('data.summary.balance', 25000)
            ->assertJsonPath('data.summary.saved_percentage', 55.56)
            ->assertJsonPath('data.summary.entries_count', 2)
            ->assertJsonPath('data.biggest_category.name', 'Rent')
            ->assertJsonPath('data.biggest_category.percentage', 65)
            ->assertJsonPath('data.by_member.0.display_name', 'You')
            ->assertJsonPath('data.by_member.0.amount', 7000)
            ->assertJsonPath('data.by_member.1.name', 'Ashish')
            ->assertJsonPath('data.by_member.1.amount', 13000)
            ->assertJsonCount(2, 'data.by_category');

        // 2. Household Income (type=income)
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=household&type=income')
            ->assertOk()
            ->assertJsonPath('data.type', 'income')
            ->assertJsonPath('data.summary.entries_count', 2)
            ->assertJsonPath('data.biggest_category.name', 'Salary')
            ->assertJsonPath('data.by_member.0.display_name', 'You')
            ->assertJsonPath('data.by_member.0.amount', 42000)
            ->assertJsonPath('data.by_member.1.name', 'Ashish')
            ->assertJsonPath('data.by_member.1.amount', 3000)
            ->assertJsonCount(2, 'data.by_category');

        // 3. Personal scope -> by_member empty, includes only Urvish's personal expenses when visibility=personal
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=personal&type=expense&visibility=personal')
            ->assertOk()
            ->assertJsonPath('data.scope', 'personal')
            ->assertJsonPath('data.summary.total_spend', 500)
            ->assertJsonCount(0, 'data.by_member')
            ->assertJsonCount(1, 'data.by_category');
    }

    public function test_v2_reports_handles_empty_month_negative_balance_and_cache_isolation(): void
    {
        $family = Family::create(['name' => 'Test Family', 'currency' => 'INR']);
        $user = User::create(['name' => 'Urvish', 'email' => 'urvish.edge@example.com', 'password' => 'secret123']);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $food = Category::create(['name' => 'Food', 'slug' => 'food', 'type' => 'expense', 'color' => '#F97316']);
        $salary = Category::create(['name' => 'Salary', 'slug' => 'salary', 'type' => 'income', 'color' => '#10B981']);

        // 1. Empty month -> zero totals, null biggest_category, empty by_category
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=1&year=2026&scope=household&type=expense')
            ->assertOk()
            ->assertJsonPath('data.summary.total_income', 0)
            ->assertJsonPath('data.summary.total_spend', 0)
            ->assertJsonPath('data.summary.balance', 0)
            ->assertJsonPath('data.summary.saved_percentage', 0)
            ->assertJsonPath('data.summary.daily_average', 0)
            ->assertJsonPath('data.biggest_category', null)
            ->assertJsonCount(0, 'data.by_category');

        // 2. Overspent month (spending > income) -> negative balance and negative saved_percentage
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $salary->id, 'type' => 'income', 'amount' => 100000, 'date' => '2026-12-05', 'visibility' => 'shared']);
        Transaction::create(['family_id' => $family->id, 'user_id' => $user->id, 'category_id' => $food->id, 'type' => 'expense', 'amount' => 150000, 'date' => '2026-12-10', 'visibility' => 'shared']);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=household&type=expense')
            ->assertOk()
            ->assertJsonPath('data.summary.balance', -500)
            ->assertJsonPath('data.summary.saved_percentage', -50);

        // 3. Cache isolation (income vs expense, personal vs household) & invalidation on write
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=household&type=income')
            ->assertOk()
            ->assertJsonPath('data.type', 'income')
            ->assertJsonPath('data.by_category.0.name', 'Salary');

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=personal&type=expense&visibility=personal')
            ->assertOk()
            ->assertJsonPath('data.summary.total_spend', 0);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=personal&type=expense')
            ->assertOk()
            ->assertJsonPath('data.summary.total_spend', 1500);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '500.00',
                'date' => '2026-12-12',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/v2/reports?month=12&year=2026&scope=household&type=expense')
            ->assertOk()
            ->assertJsonPath('data.summary.total_spend', 2000)
            ->assertJsonPath('data.summary.balance', -1000);
    }
}
