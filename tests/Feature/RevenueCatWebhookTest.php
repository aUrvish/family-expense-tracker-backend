<?php

namespace Tests\Feature;

use App\Jobs\ProcessRevenueCatEventJob;
use App\Models\Category;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RevenueCatWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'revenuecat.webhook_auth' => 'test-rc-secret',
            'revenuecat.accept_sandbox' => true,
            'revenuecat.plans.pro.member_limit' => 5,
        ]);
    }

    /**
     * Build a valid RevenueCat webhook payload.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function makePayload(array $overrides = []): array
    {
        return [
            'api_version' => '1.0',
            'event' => array_merge([
                'id' => 'rc_evt_1',
                'type' => 'INITIAL_PURCHASE',
                'app_user_id' => '1',
                'product_id' => 'pro_monthly',
                'environment' => 'PRODUCTION',
                'event_timestamp_ms' => 1798000000000,
                'expiration_at_ms' => 1800678400000,
            ], $overrides),
        ];
    }

    public function test_wrong_authorization_returns_401(): void
    {
        $this->postJson('/api/revenuecat/webhook', $this->makePayload(), [
            'Authorization' => 'wrong-secret',
        ])->assertStatus(401);

        $this->postJson('/api/revenuecat/webhook', $this->makePayload())
            ->assertStatus(401);
    }

    public function test_test_event_returns_200(): void
    {
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'rc_evt_test',
            'type' => 'TEST',
        ]), [
            'Authorization' => 'test-rc-secret',
        ])->assertOk();
    }

    public function test_duplicate_event_is_ignored_and_only_dispatches_once(): void
    {
        Queue::fake();

        $payload = $this->makePayload(['id' => 'rc_evt_dup']);

        $this->postJson('/api/revenuecat/webhook', $payload, [
            'Authorization' => 'test-rc-secret',
        ])->assertOk();

        $this->postJson('/api/revenuecat/webhook', $payload, [
            'Authorization' => 'test-rc-secret',
        ])->assertOk()->assertJsonPath('data.duplicate', true);

        $this->assertTrue(Cache::has('rc_event:rc_evt_dup'));
        Queue::assertPushed(ProcessRevenueCatEventJob::class, 1);
    }

    public function test_purchase_cancellation_billing_issue_and_expiration_lifecycle(): void
    {
        $owner = User::factory()->create();
        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR']);
        $family->users()->attach($owner->id, ['role' => 'owner']);

        // 1. INITIAL_PURCHASE -> pro
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_purchase',
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $owner->id,
            'product_id' => 'pro_monthly',
            'event_timestamp_ms' => 1798000000000,
            'expiration_at_ms' => 1800678400000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('pro', $family->plan);
        $this->assertSame(5, $family->planLimit('member_limit'));

        // 2. CANCELLATION -> stays pro until expiry
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_cancel',
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1798100000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('pro', $family->plan);
        $this->assertSame(1798100000000, Cache::get("rc_last_event_at:{$family->id}"));

        // 3. BILLING_ISSUE -> stays pro
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_billing',
            'type' => 'BILLING_ISSUE',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1798200000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('pro', $family->plan);
        $this->assertSame(1798200000000, Cache::get("rc_last_event_at:{$family->id}"));

        // 4. EXPIRATION -> free
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_expire',
            'type' => 'EXPIRATION',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1800700000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('free', $family->plan);
        $this->assertSame(2, $family->planLimit('member_limit'));
    }

    public function test_member_limit_override_survives_all_events(): void
    {
        $owner = User::factory()->create();
        $family = Family::create([
            'name' => 'Custom Limit Family',
            'currency' => 'USD',
            'member_limit_override' => 10,
            'recurring_limit_override' => 3,
            'history_days_override' => 730,
        ]);
        $family->users()->attach($owner->id, ['role' => 'owner']);

        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_override_1',
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1798000000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_override_2',
            'type' => 'EXPIRATION',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1799000000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('free', $family->plan);
        $this->assertSame(10, $family->member_limit_override);
        $this->assertSame(10, $family->planLimit('member_limit'));
        $this->assertSame(3, $family->planLimit('recurring_limit'));
        $this->assertSame(730, $family->planLimit('history_days'));

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/subscription/status')
            ->assertOk()
            ->assertJsonPath('data.plan', 'free')
            ->assertJsonPath('data.member_limit', 10)
            ->assertJsonPath('data.recurring_limit', 3)
            ->assertJsonPath('data.history_days', 730);
    }

    public function test_out_of_order_event_is_ignored(): void
    {
        $owner = User::factory()->create();
        $family = Family::create([
            'name' => 'Order Family',
            'currency' => 'USD',
            'plan' => 'pro',
        ]);
        $family->users()->attach($owner->id, ['role' => 'owner']);
        Cache::put("rc_last_event_at:{$family->id}", 1799000000000, now()->addDays(30));

        // Older EXPIRATION event arrives late -> must be ignored
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_stale_expire',
            'type' => 'EXPIRATION',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1798000000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('pro', $family->plan);
        $this->assertSame(1799000000000, Cache::get("rc_last_event_at:{$family->id}"));
    }

    public function test_sandbox_event_is_stored_and_ignored_when_disabled(): void
    {
        config(['revenuecat.accept_sandbox' => false]);

        $owner = User::factory()->create();
        $family = Family::create(['name' => 'Sandbox Family', 'currency' => 'USD']);
        $family->users()->attach($owner->id, ['role' => 'owner']);

        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_sandbox_ignored',
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $owner->id,
            'environment' => 'SANDBOX',
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('free', $family->plan);
        $this->assertTrue(Cache::has('rc_event:evt_sandbox_ignored'));
    }

    public function test_member_limit_is_enforced_and_subscription_status_respects_role(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $thirdUser = User::factory()->create();

        $family = Family::create([
            'name' => 'Limit Family',
            'currency' => 'INR',
            'plan' => 'free',
        ]);
        $family->users()->attach($owner->id, ['role' => 'owner']);
        $family->users()->attach($member->id, ['role' => 'member']);

        // Owner sees plan, usage, limits, and is_owner
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/subscription/status')
            ->assertOk()
            ->assertJsonPath('data.plan', 'free')
            ->assertJsonPath('data.member_limit', 2)
            ->assertJsonPath('data.members_used', 2)
            ->assertJsonPath('data.recurring_limit', 1)
            ->assertJsonPath('data.recurring_used', 0)
            ->assertJsonPath('data.history_days', 90)
            ->assertJsonPath('data.is_owner', true);

        // Member sees plan, usage, limits, and is_owner false
        $this->actingAs($member)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/subscription/status')
            ->assertOk()
            ->assertJsonPath('data.plan', 'free')
            ->assertJsonPath('data.member_limit', 2)
            ->assertJsonPath('data.members_used', 2)
            ->assertJsonPath('data.recurring_limit', 1)
            ->assertJsonPath('data.is_owner', false);

        // Free limit (2) reached -> owner cannot create new invitation
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/family/invitations')
            ->assertStatus(422);

        // Existing invite cannot be accepted when limit is reached
        $invitation = FamilyInvitation::create([
            'family_id' => $family->id,
            'created_by' => $owner->id,
            'code' => 'LIMITFULL1',
            'expires_at' => now()->addDays(2),
        ]);

        $thirdFamily = Family::create(['name' => 'Third', 'currency' => 'INR']);
        $thirdFamily->users()->attach($thirdUser->id, ['role' => 'owner']);

        $this->actingAs($thirdUser)
            ->withHeader('X-Family-Id', $thirdFamily->id)
            ->postJson('/api/families', ['invite_code' => $invitation->code])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['invite_code']);

        // Also blocked on register with invite_code
        $this->postJson('/api/register', [
            'name' => 'Fourth User',
            'email' => 'fourth@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'invite_code' => $invitation->code,
        ])->assertStatus(422)->assertJsonValidationErrors(['invite_code']);
    }

    public function test_max_plan_unlocks_unlimited_limits_and_user_family_limit_is_enforced(): void
    {
        $owner = User::factory()->create();
        $family = Family::create(['name' => 'Free Family', 'currency' => 'USD', 'plan' => 'free']);
        $family->users()->attach($owner->id, ['role' => 'owner']);

        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Subscription',
            'slug' => 'subscription',
            'type' => 'expense',
        ]);

        // 1. Free plan allows 1 active recurring transaction, blocks 2nd
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/recurring-transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '10.00',
                'frequency' => 'monthly',
                'start_date' => now()->addDays(2)->toDateString(),
            ])
            ->assertStatus(201);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/recurring-transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '20.00',
                'frequency' => 'monthly',
                'start_date' => now()->addDays(2)->toDateString(),
            ])
            ->assertStatus(422);

        // 2. User default family_limit (5) allows 5 total families, blocks 6th unless extended in DB
        for ($i = 2; $i <= 5; $i++) {
            $this->actingAs($owner)
                ->withHeader('X-Family-Id', $family->id)
                ->postJson('/api/families', ['name' => "Family {$i}"])
                ->assertStatus(201);
        }

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/families', ['name' => 'Sixth Family'])
            ->assertStatus(422);

        $owner->update(['family_limit' => 6]);
        $this->actingAs($owner->fresh())
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/families', ['name' => 'Sixth Family'])
            ->assertStatus(201);

        // 3. Max plan webhook sets plan=max with unlimited members and recurring
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_max_purchase',
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $owner->id,
            'product_id' => 'max_yearly',
            'entitlement_ids' => ['max'],
            'event_timestamp_ms' => 1798500000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        $family->refresh();
        $this->assertSame('max', $family->plan);
        $this->assertNull($family->planLimit('member_limit'));

        $this->actingAs($owner->fresh())
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/subscription/status')
            ->assertOk()
            ->assertJsonPath('data.plan', 'max')
            ->assertJsonPath('data.member_limit', null)
            ->assertJsonPath('data.recurring_limit', null)
            ->assertJsonPath('data.history_days', 1825);

        $this->actingAs($owner->fresh())
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/recurring-transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '20.00',
                'frequency' => 'monthly',
                'start_date' => now()->addDays(2)->toDateString(),
            ])
            ->assertStatus(201);
    }

    public function test_downgrade_blocks_extra_members_with_auto_logout_pauses_recurring_and_enforces_history_days(): void
    {
        $owner = User::factory()->create();
        $member1 = User::factory()->create();
        $extraMember = User::factory()->create(['password' => 'secret123']);

        $family = Family::create(['name' => 'Downgrade Family', 'currency' => 'INR', 'plan' => 'pro']);
        $family->users()->attach($owner->id, ['role' => 'owner', 'created_at' => now()->subDays(10)]);
        $family->users()->attach($member1->id, ['role' => 'member', 'created_at' => now()->subDays(5)]);
        $family->users()->attach($extraMember->id, ['role' => 'member', 'created_at' => now()->subDay()]);

        $extraToken = $extraMember->createToken('auth_token')->plainTextToken;

        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Bills',
            'slug' => 'bills',
            'type' => 'expense',
        ]);

        // Two active recurring transactions on Pro
        $recurring1 = RecurringTransaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 10000,
            'frequency' => 'monthly',
            'start_date' => now()->addDays(2)->toDateString(),
            'next_due_date' => now()->addDays(2)->toDateString(),
            'status' => 'active',
            'created_at' => now()->subDays(5),
        ]);
        $recurring2 = RecurringTransaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 20000,
            'frequency' => 'monthly',
            'start_date' => now()->addDays(2)->toDateString(),
            'next_due_date' => now()->addDays(2)->toDateString(),
            'status' => 'active',
            'created_at' => now()->subDay(),
        ]);

        // One old transaction (>90 days) and one recent transaction
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 50000,
            'date' => now()->subDays(120)->toDateString(),
            'visibility' => 'shared',
        ]);
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 30000,
            'date' => now()->subDays(5)->toDateString(),
            'visibility' => 'shared',
        ]);

        // Downgrade to Free via EXPIRATION webhook
        $this->postJson('/api/revenuecat/webhook', $this->makePayload([
            'id' => 'evt_downgrade_1',
            'type' => 'EXPIRATION',
            'app_user_id' => (string) $owner->id,
            'event_timestamp_ms' => 1800000000000,
        ]), ['Authorization' => 'test-rc-secret'])->assertOk();

        // 1. Oldest 2 members remain active; 3rd (newest) member is auto-logged out & blocked from login
        $this->withToken($extraToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('message', 'Your family has exceeded its member limit. Please ask the family owner to upgrade the plan.');

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson('/api/login', [
            'email' => $extraMember->email,
            'password' => 'secret123',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'Your family has exceeded its member limit. Please ask the family owner to upgrade the plan.');

        // 2. Oldest recurring stays active; 2nd recurring is auto-paused and cannot be resumed
        $this->assertSame('active', $recurring1->fresh()->status);
        $this->assertSame('paused', $recurring2->fresh()->status);

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/recurring-transaction/save', [
                'id' => $recurring2->id,
                'status' => 'active',
            ])
            ->assertStatus(422);

        // 3. History days (90) hides 120-day-old transaction without deleting it
        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/transaction')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        $this->assertDatabaseCount('transactions', 2);
    }
}
