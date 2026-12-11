<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Debt;
use App\Models\Family;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create(['code' => 'USD', 'name' => 'United States Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimal_places' => 2, 'is_active' => true]);
        Currency::create(['code' => 'JPY', 'name' => 'Japanese Yen', 'symbol' => '¥', 'decimal_places' => 0, 'is_active' => true]);
        Currency::create(['code' => 'KWD', 'name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'decimal_places' => 3, 'is_active' => true]);
        Currency::create(['code' => 'XXX', 'name' => 'Inactive', 'symbol' => 'X', 'decimal_places' => 2, 'is_active' => false]);
    }

    public function test_family_onboarding_selects_currency_and_rejects_unsupported(): void
    {
        $reg = $this->postJson('/api/register', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'family_name' => 'Asha Family',
            'currency' => 'INR',
        ]);

        $reg->assertStatus(201)
            ->assertJsonPath('data.families.0.currency', 'INR');

        $token = $reg->json('data.access_token');
        $familyId = $reg->json('data.families.0.id');

        // Creating a second family with KWD
        $this->withToken($token)
            ->withHeader('X-Family-Id', $familyId)
            ->postJson('/api/families', [
                'name' => 'Kuwait Family',
                'currency' => 'kwd',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.family.currency', 'KWD');

        // Reject unsupported currency
        $this->withToken($token)
            ->withHeader('X-Family-Id', $familyId)
            ->postJson('/api/families', [
                'name' => 'Bad Family',
                'currency' => 'XXX',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);
    }

    public function test_owner_can_change_currency_before_financial_records_exist_and_is_blocked_after(): void
    {
        $family = Family::create(['name' => 'Test Family', 'currency' => 'USD']);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret123']);
        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret123']);
        $family->users()->attach($owner->id, ['role' => 'owner']);
        $family->users()->attach($member->id, ['role' => 'member']);

        $ownerToken = $owner->createToken('auth_token')->plainTextToken;
        $memberToken = $member->createToken('auth_token')->plainTextToken;

        // Member cannot change currency
        $this->withToken($memberToken)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/settings', ['currency' => 'INR'])
            ->assertStatus(403);

        auth()->forgetGuards();

        // Owner CAN change currency while no financial records exist
        $this->withToken($ownerToken)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/settings', ['currency' => 'INR'])
            ->assertOk()
            ->assertJsonPath('data.currency', 'INR');

        $this->assertSame('INR', $family->fresh()->currency);

        // Add a transaction -> currency changes must now be rejected
        $category = Category::create(['name' => 'Food', 'slug' => 'food', 'type' => 'expense', 'icon' => 'cart', 'color' => '#10B981']);
        Transaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 150050,
            'date' => now()->toDateTimeString(),
            'visibility' => 'shared',
        ]);

        $this->withToken($ownerToken)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/settings', ['currency' => 'USD'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);

        $this->assertSame('INR', $family->fresh()->currency);
    }

    public function test_budget_debt_and_recurring_also_block_currency_change(): void
    {
        $category = Category::create(['name' => 'Food', 'slug' => 'food-block', 'type' => 'expense', 'icon' => 'cart', 'color' => '#10B981']);

        foreach (['budget', 'debt', 'recurring'] as $kind) {
            $family = Family::create(['name' => "Family {$kind}", 'currency' => 'USD']);
            $owner = User::create(['name' => 'Owner', 'email' => "owner.{$kind}@example.com", 'password' => 'secret123']);
            $family->users()->attach($owner->id, ['role' => 'owner']);
            $token = $owner->createToken('auth_token')->plainTextToken;

            if ($kind === 'budget') {
                Budget::create(['family_id' => $family->id, 'category_id' => $category->id, 'amount' => 10000]);
            } elseif ($kind === 'debt') {
                Debt::create([
                    'family_id' => $family->id,
                    'user_id' => $owner->id,
                    'person_name' => 'Bob',
                    'type' => 'lent',
                    'amount' => 5000,
                    'date' => now()->toDateString(),
                    'visibility' => 'shared',
                    'status' => 'pending',
                ]);
            } else {
                RecurringTransaction::create([
                    'family_id' => $family->id,
                    'user_id' => $owner->id,
                    'category_id' => $category->id,
                    'type' => 'expense',
                    'amount' => 2500,
                    'frequency' => 'monthly',
                    'interval' => 1,
                    'start_date' => now()->toDateString(),
                    'next_due_date' => now()->toDateString(),
                    'status' => 'active',
                    'visibility' => 'shared',
                ]);
            }

            auth()->forgetGuards();
            $this->withToken($token)
                ->withHeader('X-Family-Id', $family->id)
                ->postJson('/api/settings', ['currency' => 'INR'])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['currency']);
        }
    }

    public function test_currency_change_remains_blocked_after_soft_deleting_transaction(): void
    {
        $family = Family::create(['name' => 'Soft Delete Family', 'currency' => 'USD']);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner.soft@example.com', 'password' => 'secret123']);
        $family->users()->attach($owner->id, ['role' => 'owner']);
        $token = $owner->createToken('auth_token')->plainTextToken;

        $category = Category::create(['name' => 'Food', 'slug' => 'food-soft', 'type' => 'expense', 'icon' => 'cart', 'color' => '#10B981']);
        $tx = Transaction::create([
            'family_id' => $family->id,
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'type' => 'expense',
            'amount' => 1500,
            'date' => now()->toDateTimeString(),
            'visibility' => 'shared',
        ]);
        $tx->delete();

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/settings', ['currency' => 'INR'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);
    }
}
