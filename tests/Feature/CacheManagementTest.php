<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CacheManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_report_budget_and_category_responses_are_cached_and_invalidated_on_write(): void
    {
        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR']);
        $user = User::factory()->create(['name' => 'Anita']);
        $family->users()->attach($user->id, ['role' => 'owner']);

        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Food',
            'slug' => 'food',
            'type' => 'expense',
        ]);

        // 1. Prime dashboard, report, budget, and category caches
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 0);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=household')
            ->assertOk()
            ->assertJsonPath('data.total_spend', 0);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_spent', 0);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // 2. Second dashboard call should hit cache (no transaction queries executed)
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();

        $this->assertStringNotContainsString('transactions', $queries);

        // 3. Creating a transaction bumps family cache version and returns fresh totals
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '450.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $this->assertSame(2, (int) Cache::get("family:{$family->id}:v"));

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 450);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=household')
            ->assertOk()
            ->assertJsonPath('data.total_spend', 450);

        // 4. Saving a budget bumps cache and updates budget summary
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $category->id,
                'amount' => '1000.00',
            ])
            ->assertStatus(201);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_budget', 1000)
            ->assertJsonPath('data.summary.total_spent', 450);
    }

    public function test_family_cache_invalidation_is_isolated_per_family_and_currencies_refresh_on_change(): void
    {
        $familyA = Family::create(['name' => 'Family A', 'currency' => 'USD']);
        $familyB = Family::create(['name' => 'Family B', 'currency' => 'USD']);
        $user = User::factory()->create();

        $familyA->users()->attach($user->id, ['role' => 'owner']);
        $familyB->users()->attach($user->id, ['role' => 'owner']);

        $catA = Category::create([
            'family_id' => $familyA->id,
            'name' => 'Travel',
            'slug' => 'travel-a',
            'type' => 'expense',
        ]);

        // Prime Family B dashboard cache (v1)
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $familyB->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk();

        // Write in Family A -> only Family A version bumps
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $familyA->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $catA->id,
                'type' => 'expense',
                'amount' => '100.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $this->assertSame(2, (int) Cache::get("family:{$familyA->id}:v"));
        $this->assertNull(Cache::get("family:{$familyB->id}:v"));

        // Currency cache refreshes when a Currency record is created/updated
        $this->getJson('/api/currency')->assertOk();
        $this->assertTrue(Cache::has('currencies:active'));

        Currency::updateOrCreate(['code' => 'CAD'], [
            'name' => 'Canadian Dollar',
            'symbol' => 'CA$',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        $this->assertFalse(Cache::has('currencies:active'));
    }
}
