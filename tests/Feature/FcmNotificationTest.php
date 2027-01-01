<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Debt;
use App\Models\DeviceToken;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\RecurringTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use Tests\TestCase;

class FcmNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_save_reassign_and_delete_fcm_tokens_including_on_logout(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        // Save token for User A
        $this->actingAs($userA)
            ->postJson('/api/fcm-token', [
                'token' => 'device-token-123',
            ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.device_token.user_id', $userA->id);

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $userA->id,
            'token' => 'device-token-123',
        ]);

        // User B logs in on the same phone -> token is reassigned without duplicates
        $this->actingAs($userB)
            ->postJson('/api/fcm-token', [
                'token' => 'device-token-123',
            ])
            ->assertOk();

        $this->assertDatabaseCount('device_tokens', 1);
        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $userB->id,
            'token' => 'device-token-123',
        ]);

        // Delete specific token via DELETE /api/fcm-token
        $this->actingAs($userB)
            ->deleteJson('/api/fcm-token', ['token' => 'device-token-123'])
            ->assertOk();

        $this->assertDatabaseMissing('device_tokens', ['token' => 'device-token-123']);

        // Save token again and delete via POST /api/logout
        DeviceToken::create([
            'user_id' => $userB->id,
            'token' => 'logout-token-456',
        ]);

        $token = $userB->createToken('auth_token')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/logout', ['fcm_token' => 'logout-token-456'])
            ->assertOk();

        $this->assertDatabaseMissing('device_tokens', ['token' => 'logout-token-456']);
    }

    public function test_user_can_update_notification_preferences_via_settings(): void
    {
        Currency::updateOrCreate(['code' => 'USD'], [
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        $user = User::factory()->create();
        $family = Family::create(['name' => 'Test Family', 'currency' => 'USD']);
        $family->users()->attach($user->id, ['role' => 'owner']);

        $this->actingAs($user)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/settings', [
                'family_spend_alerts' => false,
                'budget_alerts' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.family_spend_alerts', false)
            ->assertJsonPath('data.budget_alerts', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'family_spend_alerts' => 0,
            'budget_alerts' => 0,
        ]);
    }

    public function test_shared_transaction_notifies_opted_in_family_members_and_never_notifies_personal(): void
    {
        Queue::fake();

        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $creator = User::factory()->create(['name' => 'Anita']);
        $optedInMember = User::factory()->create(['name' => 'Rakesh', 'family_spend_alerts' => true]);
        $optedOutMember = User::factory()->create(['name' => 'Meera', 'family_spend_alerts' => false]);

        $family->users()->attach($creator->id, ['role' => 'owner']);
        $family->users()->attach($optedInMember->id, ['role' => 'member']);
        $family->users()->attach($optedOutMember->id, ['role' => 'member']);

        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Groceries',
            'slug' => 'groceries',
            'type' => 'expense',
        ]);

        // Personal transaction must never dispatch notification
        $this->actingAs($creator)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '150.00',
                'date' => now()->toDateString(),
                'note' => 'Secret snack',
                'visibility' => 'personal',
            ])
            ->assertStatus(201);

        Queue::assertNothingPushed();

        // Shared transaction notifies only optedInMember with deep-link payload
        $response = $this->actingAs($creator)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '250.50',
                'date' => now()->toDateString(),
                'note' => 'Vegetables',
                'payment_method' => 'UPI',
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $transactionId = (string) $response->json('data.id');

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($optedInMember, $transactionId): bool {
            return $job->userIds === [$optedInMember->id]
                && ($job->data['type'] ?? null) === 'family_spend'
                && ($job->data['screen'] ?? null) === 'TransactionDetail'
                && ($job->data['transaction_id'] ?? null) === $transactionId;
        });
    }

    public function test_budget_threshold_alert_respects_budget_alerts_preference(): void
    {
        Queue::fake();

        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $creator = User::factory()->create(['budget_alerts' => true]);
        $mutedMember = User::factory()->create(['budget_alerts' => false]);

        $family->users()->attach($creator->id, ['role' => 'owner']);
        $family->users()->attach($mutedMember->id, ['role' => 'member']);

        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Food',
            'slug' => 'food',
            'type' => 'expense',
        ]);

        Budget::create([
            'family_id' => $family->id,
            'category_id' => $category->id,
            'amount' => 100000, // 1000.00
        ]);

        $this->actingAs($creator)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/transaction/save', [
                'category_id' => $category->id,
                'type' => 'expense',
                'amount' => '950.00',
                'date' => now()->toDateString(),
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($creator): bool {
            return $job->userIds === [$creator->id]
                && ($job->data['type'] ?? null) === 'budget_alert'
                && ($job->data['screen'] ?? null) === 'Budgets';
        });
    }

    public function test_debt_recurring_and_family_invite_notifications_dispatch_expected_payloads(): void
    {
        Queue::fake();

        $family = Family::create(['name' => 'Sharma Family', 'currency' => 'INR', 'plan' => 'pro']);
        $owner = User::factory()->create(['name' => 'Anita']);
        $member = User::factory()->create(['name' => 'Rakesh']);

        $family->users()->attach($owner->id, ['role' => 'owner']);
        $family->users()->attach($member->id, ['role' => 'member']);

        Category::create([
            'family_id' => $family->id,
            'name' => 'Others',
            'slug' => 'others',
            'type' => 'expense',
        ]);

        // 1. Shared debt added & settled -> credit_debit / CreditDebit
        $debtResponse = $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Suresh',
                'type' => 'lent',
                'amount' => '500.00',
                'date' => now()->toDateString(),
                'visibility' => 'shared',
            ])
            ->assertStatus(201);

        $debtId = $debtResponse->json('data.id');

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($member): bool {
            return $job->userIds === [$member->id]
                && ($job->data['type'] ?? null) === 'credit_debit'
                && ($job->data['screen'] ?? null) === 'CreditDebit';
        });

        $this->actingAs($owner)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", [
                'amount' => '250.00',
                'date' => now()->toDateString(),
            ])
            ->assertOk();

        // 2. Recurring transaction executed -> recurring / RecurringTransactions
        $category = Category::create([
            'family_id' => $family->id,
            'name' => 'Rent',
            'slug' => 'rent',
            'type' => 'expense',
        ]);

        RecurringTransaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 150000,
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_due_date' => now()->toDateString(),
            'visibility' => 'shared',
            'status' => 'active',
        ]);

        $this->artisan('recurring:process')->assertSuccessful();

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($owner, $member): bool {
            return count($job->userIds) === 2
                && in_array($owner->id, $job->userIds, true)
                && in_array($member->id, $job->userIds, true)
                && ($job->data['type'] ?? null) === 'recurring'
                && ($job->data['screen'] ?? null) === 'RecurringTransactions';
        });

        // 3. Family member joined via invite code -> family_invite / Family
        $invitation = FamilyInvitation::create([
            'family_id' => $family->id,
            'created_by' => $owner->id,
            'code' => 'JOIN1234',
            'expires_at' => now()->addDays(2),
        ]);

        $joiner = User::factory()->create(['name' => 'Dadaji']);
        $joinerFamily = Family::create(['name' => 'Dadaji Family', 'currency' => 'INR']);
        $joinerFamily->users()->attach($joiner->id, ['role' => 'owner']);

        $this->actingAs($joiner)
            ->withHeader('X-Family-Id', $joinerFamily->id)
            ->postJson('/api/families', [
                'invite_code' => $invitation->code,
            ])
            ->assertOk();

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($owner): bool {
            return $job->userIds === [$owner->id]
                && ($job->data['type'] ?? null) === 'family_invite'
                && ($job->data['screen'] ?? null) === 'Family';
        });
    }

    public function test_fcm_service_stringifies_data_and_prunes_invalid_or_unregistered_tokens(): void
    {
        $user = User::factory()->create();

        DeviceToken::create(['user_id' => $user->id, 'token' => 'valid-token']);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'unregistered-token']);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'invalid-token']);

        $report = MulticastSendReport::withItems([
            SendReport::success(MessageTarget::with('token', 'valid-token'), ['name' => 'projects/test/messages/1']),
            SendReport::failure(MessageTarget::with('token', 'unregistered-token'), new NotFound('Requested entity was not found.')),
            SendReport::failure(MessageTarget::with('token', 'invalid-token'), new InvalidMessage('Invalid registration token.')),
        ]);

        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('sendMulticast')
            ->once()
            ->withArgs(function (CloudMessage $message, array $tokens): bool {
                $payload = $message->jsonSerialize();
                $data = $payload['data'] ?? [];

                foreach ($data as $value) {
                    if (! is_string($value)) {
                        return false;
                    }
                }

                return count($tokens) === 3
                    && ($data['type'] ?? null) === 'family_spend'
                    && ($data['count'] ?? null) === '42'
                    && ($data['flag'] ?? null) === 'true';
            })
            ->andReturn($report);

        $this->app->instance(Messaging::class, $messaging);

        (new SendFcmNotificationJob(
            [$user->id],
            'Test Title',
            'Test Body',
            [
                'type' => 'family_spend',
                'count' => 42,
                'flag' => true,
            ]
        ))->handle();

        $this->assertDatabaseHas('device_tokens', ['token' => 'valid-token']);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'unregistered-token']);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'invalid-token']);
    }
}
