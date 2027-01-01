<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\RecurringTransaction;
use App\Models\User;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CacheManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_family_cache_version_initialization_and_eviction_recovery(): void
    {
        $familyId = '11111111-1111-1111-1111-111111111111';

        // First bump on uninitialized key must advance strictly past initial version
        $vAfterFirstBump = FamilyCache::bump($familyId);
        $this->assertSame($vAfterFirstBump, FamilyCache::version($familyId));

        $vAfterSecondBump = FamilyCache::bump($familyId);
        $this->assertSame($vAfterFirstBump + 1, $vAfterSecondBump);

        // Store an entry under the current version, then simulate version key eviction
        $oldKey = FamilyCache::key($familyId, 'dashboard:u1:2026-12');
        Cache::put($oldKey, 'stale-value', 600);
        Cache::forget("family:{$familyId}:v");

        $vAfterEviction = FamilyCache::version($familyId);
        $this->assertNotSame($vAfterFirstBump, $vAfterEviction);
        $this->assertNotSame($vAfterSecondBump, $vAfterEviction);
        $this->assertNull(Cache::get(FamilyCache::key($familyId, 'dashboard:u1:2026-12')));
    }

    public function test_transaction_create_update_delete_restore_and_user_isolation(): void
    {
        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $anita = User::factory()->create(['name' => 'Anita']);
        $rakesh = User::factory()->create(['name' => 'Rakesh']);
        $family->users()->attach($anita->id, ['role' => 'owner']);
        $family->users()->attach($rakesh->id, ['role' => 'member']);

        $food = Category::create([
            'family_id' => $family->id,
            'name' => 'Food',
            'slug' => 'food',
            'type' => 'expense',
        ]);

        // Prime both users' dashboard & report caches
        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 0);

        $this->actingAs($rakesh)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.personal.total_spend', 0);

        // Second dashboard call hits cache (no transaction queries)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        $this->assertStringNotContainsString('transactions', $queries);

        // 1. Create personal transaction for Anita -> only Anita's personal spend updates
        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '120.00',
                'date' => '2026-12-05',
                'visibility' => 'personal',
            ])
            ->assertStatus(201);

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.personal.total_spend', 120)
            ->assertJsonPath('data.household.total_spend', 0);

        $this->actingAs($rakesh)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.personal.total_spend', 0);

        // 2. Create shared transaction -> updates household dashboard & report
        $txResponse = $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '450.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $txId = $txResponse->json('data.id');

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/reports?month=12&year=2026&scope=household&week=2')
            ->assertOk()
            ->assertJsonPath('data.total_spend', 450)
            ->assertJsonPath('data.by_category.0.amount', 450);

        // 3. Update shared transaction -> updates totals
        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'id' => $txId,
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '600.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])
            ->assertOk();

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 600);

        // 4. Delete and restore transaction -> both invalidate cache
        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/transaction/{$txId}")
            ->assertOk();

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 0);

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/transaction/{$txId}/restore")
            ->assertOk();

        $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 600);
    }

    public function test_budget_category_debt_recurring_trash_and_member_profile_mutations_invalidate_cache(): void
    {
        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $owner = User::factory()->create(['name' => 'Anita', 'email' => 'anita@example.com']);
        $member = User::factory()->create(['name' => 'Rakesh', 'email' => 'rakesh@example.com']);
        $family->users()->attach($owner->id, ['role' => 'owner']);
        $family->users()->attach($member->id, ['role' => 'member']);

        Category::create([
            'family_id' => $family->id,
            'name' => 'Others',
            'slug' => 'others',
            'type' => 'expense',
        ]);

        // 1. Category create -> update -> delete -> restore
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $catResponse = $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/category/save', [
                'name' => 'Groceries',
                'type' => 'expense',
            ])
            ->assertStatus(201);
        $catId = $catResponse->json('data.id');

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/category/save', [
                'id' => $catId,
                'name' => 'Supermarket',
                'type' => 'expense',
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Supermarket']);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/category/{$catId}")
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/category/{$catId}/restore")
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/category')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 2. Budget create -> update -> delete
        $budgetResponse = $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'category_id' => $catId,
                'amount' => '1000.00',
            ])
            ->assertStatus(201);
        $budgetId = $budgetResponse->json('data.id');

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_budget', 1000);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/budget/save', [
                'id' => $budgetId,
                'category_id' => $catId,
                'amount' => '1500.00',
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_budget', 1500);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/budget/{$budgetId}")
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/budget?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_budget', 0);

        // 3. Debt create -> settle -> delete -> restore
        $debtResponse = $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Suresh',
                'type' => 'lent',
                'amount' => '500.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);
        $debtId = $debtResponse->json('data.id');

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.credit_debit.you_will_get', 500);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", [
                'amount' => '200.00',
                'date' => '2026-12-11',
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.credit_debit.you_will_get', 300);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/debt/{$debtId}")
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.credit_debit.you_will_get', 0);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/restore")
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.credit_debit.you_will_get', 300);

        // 4. Member join and profile update invalidate family members & dashboard caches
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/family/members')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $invitation = FamilyInvitation::create([
            'family_id' => $family->id,
            'created_by' => $owner->id,
            'code' => 'CACHE123',
            'expires_at' => now()->addDays(2),
        ]);

        $joiner = User::factory()->create(['name' => 'Dadaji']);
        $joinerFamily = Family::create(['name' => 'Dadaji Family', 'currency' => 'INR']);
        $joinerFamily->users()->attach($joiner->id, ['role' => 'owner']);

        $this->actingAs($joiner)
            ->withHeader('X-Family-Id', $joinerFamily->id)
            ->postJson('/api/families', ['invite_code' => $invitation->code])
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/family/members')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($member)
            ->withHeader('X-Family-Id', $family->id)
            ->putJson('/api/profile', ['name' => 'Rakesh Updated'])
            ->assertOk();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/family/members')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Rakesh Updated']);

        // 5. Recurring transaction generation & trash empty (after 500.00 lent expense from step 3 -> 500 + 300 = 800)
        $monthNow = now()->month;
        $yearNow = now()->year;

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson("/api/dashboard?month={$monthNow}&year={$yearNow}")
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 500);

        RecurringTransaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $catId,
            'type' => 'expense',
            'amount' => 30000,
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_due_date' => now()->toDateString(),
            'visibility' => 'shared',
            'status' => 'active',
        ]);

        $this->artisan('recurring:process')->assertSuccessful();

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson("/api/dashboard?month={$monthNow}&year={$yearNow}")
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 800);

        // Trash empty bumps version
        $versionBeforeTrash = FamilyCache::version($family->id);
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson('/api/trash/empty')
            ->assertOk();
        $this->assertGreaterThan($versionBeforeTrash, FamilyCache::version($family->id));
    }

    public function test_currency_code_change_and_activation_invalidate_old_and_new_keys_and_families_stay_isolated(): void
    {
        $familyA = Family::create(['name' => 'Family A', 'currency' => 'USD']);
        $familyB = Family::create(['name' => 'Family B', 'currency' => 'USD']);
        $user = User::factory()->create(['name' => 'Anita']);

        $familyA->users()->attach($user->id, ['role' => 'owner']);
        $familyB->users()->attach($user->id, ['role' => 'owner']);

        $catA = Category::create([
            'family_id' => $familyA->id,
            'name' => 'Travel',
            'slug' => 'travel-a',
            'type' => 'expense',
        ]);

        // Prime Family B dashboard cache
        $this->actingAs($user)
            ->withHeader('X-Family-Id', $familyB->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk();

        $familyBVersionBefore = FamilyCache::version($familyB->id);

        // Write in Family A -> Family B version is untouched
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

        $this->assertSame($familyBVersionBefore, FamilyCache::version($familyB->id));

        // Currency code change invalidates both old and new lookup keys + active list
        $currency = Currency::create([
            'code' => 'ZZZ',
            'name' => 'Test Old Currency',
            'symbol' => 'Z',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        $this->getJson('/api/currency')->assertOk()->assertJsonFragment(['code' => 'ZZZ']);
        $this->assertNotNull(app(CurrencyService::class)->getCurrencyModel('ZZZ'));
        $this->assertTrue(Cache::has('currency:ZZZ'));
        $this->assertTrue(Cache::has('currencies:active'));

        $currency->update(['code' => 'YYY', 'name' => 'Test New Currency']);

        $this->assertFalse(Cache::has('currency:ZZZ'));
        $this->assertFalse(Cache::has('currency:YYY'));
        $this->assertFalse(Cache::has('currencies:active'));

        $this->getJson('/api/currency')
            ->assertOk()
            ->assertJsonFragment(['code' => 'YYY'])
            ->assertJsonMissing(['code' => 'ZZZ']);

        // Deactivating currency removes it from active list
        $currency->update(['is_active' => false]);

        $this->getJson('/api/currency')
            ->assertOk()
            ->assertJsonMissing(['code' => 'YYY']);
    }

    public function test_dashboard_grouped_query_preserves_member_ordering_and_current_user_label(): void
    {
        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $anita = User::factory()->create(['name' => 'Anita']);
        $rakesh = User::factory()->create(['name' => 'Rakesh']);
        $meera = User::factory()->create(['name' => 'Meera']);

        $family->users()->attach($anita->id, ['role' => 'owner']);
        $family->users()->attach($rakesh->id, ['role' => 'member']);
        $family->users()->attach($meera->id, ['role' => 'member']);

        $food = Category::create([
            'family_id' => $family->id,
            'name' => 'Food',
            'slug' => 'food',
            'type' => 'expense',
        ]);

        $this->actingAs($anita)->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '100.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])->assertStatus(201);

        $this->actingAs($rakesh)->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '500.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])->assertStatus(201);

        $this->actingAs($meera)->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $food->id,
                'type' => 'expense',
                'amount' => '250.00',
                'date' => '2026-12-10',
                'visibility' => 'shared',
            ])->assertStatus(201);

        // Current user ('You') is always first, remaining members sorted descending by amount
        $firstResponse = $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonPath('data.household.total_spend', 850)
            ->assertJsonPath('data.household.members.0.display_name', 'You')
            ->assertJsonPath('data.household.members.0.amount', 100)
            ->assertJsonPath('data.household.members.1.name', 'Rakesh')
            ->assertJsonPath('data.household.members.1.amount', 500)
            ->assertJsonPath('data.household.members.2.name', 'Meera')
            ->assertJsonPath('data.household.members.2.amount', 250)
            ->assertJsonCount(3, 'data.household.recent_transactions')
            ->assertJsonPath('data.household.recent_transactions.0.category.name', 'Food');

        // Cached second response must be byte-for-byte identical (including recent_transactions)
        $secondResponse = $this->actingAs($anita)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard?month=12&year=2026')
            ->assertOk()
            ->assertJsonCount(3, 'data.household.recent_transactions')
            ->assertJsonPath('data.household.recent_transactions.0.category.name', 'Food');

        $this->assertSame($firstResponse->json('data'), $secondResponse->json('data'));
    }
}
