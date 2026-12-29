<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtSettlement;
use App\Models\Family;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DebtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Category::firstOrCreate(
            ['slug' => 'others'],
            [
                'name' => 'Others',
                'slug' => 'others',
                'icon' => 'more-horizontal',
                'color' => '#94A3B8',
            ]
        );
    }

    public function test_unauthenticated_user_cannot_access_debt_endpoints(): void
    {
        $this->getJson('/api/debt')->assertStatus(401);
        $this->postJson('/api/debt/save', [])->assertStatus(401);
        $this->getJson('/api/debt/1')->assertStatus(401);
        $this->postJson('/api/debt/1/settle')->assertStatus(401);
        $this->deleteJson('/api/debt/1')->assertStatus(401);
    }

    public function test_debt_endpoints_require_family_header(): void
    {
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/debt')
            ->assertStatus(400);

        $this->withToken($token)
            ->postJson('/api/debt/save', [
                'person_name' => 'John Doe',
                'type' => 'lent',
                'amount' => 500,
            ])
            ->assertStatus(400);
    }

    public function test_user_can_create_lent_debt_and_automatically_creates_expense_transaction(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $payload = [
            'person_name' => 'John Doe',
            'type' => 'lent',
            'amount' => 5000.00,
            'date' => '2026-11-14',
            'due_date' => '2026-12-14',
            'note' => 'Emergency loan for medical bill',
            'visibility' => 'shared',
        ];

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Lent record added successfully.')
            ->assertJsonPath('data.person_name', 'John Doe')
            ->assertJsonPath('data.type', 'lent')
            ->assertJsonPath('data.amount', '5000.00')
            ->assertJsonPath('data.status', 'pending');

        $debtId = $response->json('data.id');
        $transactionId = $response->json('data.transaction_id');

        $this->assertNotNull($transactionId);

        // Verify debt in database
        $this->assertDatabaseHas('debts', [
            'id' => $debtId,
            'family_id' => $family->id,
            'user_id' => $user->id,
            'person_name' => 'John Doe',
            'type' => 'lent',
            'amount' => 500000,
            'status' => 'pending',
            'transaction_id' => $transactionId,
        ]);

        // Verify automatically created expense transaction
        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'family_id' => $family->id,
            'user_id' => $user->id,
            'type' => 'expense',
            'amount' => 500000,
            'note' => 'Lent to John Doe: Emergency loan for medical bill',
            'visibility' => 'shared',
        ]);
    }

    public function test_user_can_create_borrowed_debt_and_automatically_creates_income_transaction(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $payload = [
            'person_name' => 'Jane Smith',
            'type' => 'borrowed',
            'amount' => 12000.00,
            'date' => '2026-11-10',
            'due_date' => '2026-12-01',
            'note' => 'Borrowed for car repair',
            'visibility' => 'personal',
        ];

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Borrowed record added successfully.')
            ->assertJsonPath('data.person_name', 'Jane Smith')
            ->assertJsonPath('data.type', 'borrowed')
            ->assertJsonPath('data.amount', '12000.00')
            ->assertJsonPath('data.visibility', 'personal')
            ->assertJsonPath('data.status', 'pending');

        $debtId = $response->json('data.id');
        $transactionId = $response->json('data.transaction_id');

        $this->assertNotNull($transactionId);

        // Verify debt in database
        $this->assertDatabaseHas('debts', [
            'id' => $debtId,
            'type' => 'borrowed',
            'amount' => 1200000,
            'visibility' => 'personal',
        ]);

        // Verify automatically created income transaction
        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'type' => 'income',
            'amount' => 1200000,
            'note' => 'Borrowed from Jane Smith: Borrowed for car repair',
            'visibility' => 'personal',
        ]);
    }

    public function test_user_can_settle_lent_debt_and_creates_income_transaction(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        // Create lent debt
        $debtResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Mark',
                'type' => 'lent',
                'amount' => 3000.00,
                'note' => 'Short term cash',
            ]);

        $debtId = $debtResponse->json('data.id');

        // Settle the debt
        $settleResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle");

        $settleResponse->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Debt settled successfully.')
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settlement_transaction_id', fn ($val) => ! empty($val));

        $settlementTxId = $settleResponse->json('data.settlement_transaction_id');

        // Verify settlement transaction created with 'income' type
        $this->assertDatabaseHas('transactions', [
            'id' => $settlementTxId,
            'family_id' => $family->id,
            'user_id' => $user->id,
            'type' => 'income',
            'amount' => 300000,
            'note' => 'Settled: Received from Mark: Short term cash',
        ]);

        // Calling settle again is idempotent
        $againResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle");

        $againResponse->assertStatus(200)
            ->assertJsonPath('message', 'Debt record is already settled.');
    }

    public function test_user_can_settle_borrowed_debt_and_creates_expense_transaction(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        // Create borrowed debt
        $debtResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Uncle Dave',
                'type' => 'borrowed',
                'amount' => 8000.00,
                'note' => 'House renovation advance',
            ]);

        $debtId = $debtResponse->json('data.id');

        // Settle the debt
        $settleResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle");

        $settleResponse->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.status', 'settled');

        $settlementTxId = $settleResponse->json('data.settlement_transaction_id');

        // Verify settlement transaction created with 'expense' type
        $this->assertDatabaseHas('transactions', [
            'id' => $settlementTxId,
            'family_id' => $family->id,
            'user_id' => $user->id,
            'type' => 'expense',
            'amount' => 800000,
            'note' => 'Settled: Paid to Uncle Dave: House renovation advance',
        ]);
    }

    public function test_user_can_update_existing_debt_and_syncs_transaction(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debtResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Tom',
                'type' => 'lent',
                'amount' => 1000.00,
                'note' => 'Initial note',
            ]);

        $debtId = $debtResponse->json('data.id');
        $txId = $debtResponse->json('data.transaction_id');

        // Update amount, note, and person_name
        $updateResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Thomas',
                'type' => 'lent',
                'amount' => 1500.00,
                'note' => 'Updated note',
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.person_name', 'Thomas')
            ->assertJsonPath('data.amount', '1500.00');

        $this->assertDatabaseHas('debts', [
            'id' => $debtId,
            'person_name' => 'Thomas',
            'amount' => 150000,
            'note' => 'Updated note',
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $txId,
            'amount' => 150000,
            'note' => 'Lent to Thomas: Updated note',
        ]);
    }

    public function test_user_can_list_debts_with_visibility_and_filters(): void
    {
        $family = Family::create(['name' => 'Family A']);

        $alice = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($alice->id, ['role' => 'owner']);
        $aliceToken = $alice->createToken('auth_token')->plainTextToken;

        $bob = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($bob->id, ['role' => 'member']);

        // 1. Shared lent debt by Bob
        $bobSharedDebt = Debt::create([
            'family_id' => $family->id,
            'user_id' => $bob->id,
            'person_name' => 'Cousin Charlie',
            'type' => 'lent',
            'amount' => 2000.00,
            'date' => '2026-11-01',
            'visibility' => 'shared',
            'status' => 'pending',
        ]);

        // 2. Personal borrowed debt by Alice
        $alicePersonalDebt = Debt::create([
            'family_id' => $family->id,
            'user_id' => $alice->id,
            'person_name' => 'Friend Frank',
            'type' => 'borrowed',
            'amount' => 500.00,
            'date' => '2026-11-05',
            'visibility' => 'personal',
            'status' => 'settled',
        ]);

        // 3. Personal debt by Bob (Alice must NOT see this)
        Debt::create([
            'family_id' => $family->id,
            'user_id' => $bob->id,
            'person_name' => 'Secret Lender',
            'type' => 'borrowed',
            'amount' => 9999.00,
            'date' => '2026-11-10',
            'visibility' => 'personal',
            'status' => 'pending',
        ]);

        // Alice fetches all debts visible to her
        $response = $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt');

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.total', 2);

        $returnedIds = collect($response->json('data.data'))->pluck('id');
        $this->assertTrue($returnedIds->contains($bobSharedDebt->id));
        $this->assertTrue($returnedIds->contains($alicePersonalDebt->id));

        // Filter by type=lent
        $lentResponse = $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt?type=lent');
        $lentResponse->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.type', 'lent');

        // Filter by status=settled
        $settledResponse = $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt?status=settled');
        $settledResponse->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.status', 'settled');

        // Search by person_name
        $searchResponse = $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt?search=Charlie');
        $searchResponse->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.person_name', 'Cousin Charlie');
    }

    public function test_user_can_view_single_debt(): void
    {
        $family = Family::create(['name' => 'Family A']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debt = Debt::create([
            'family_id' => $family->id,
            'user_id' => $user->id,
            'person_name' => 'Sarah',
            'type' => 'lent',
            'amount' => 400000,
            'date' => '2026-11-12',
            'visibility' => 'shared',
            'status' => 'pending',
            'note' => 'College project funding',
        ]);

        $response = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt/'.$debt->id);

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.id', $debt->id)
            ->assertJsonPath('data.person_name', 'Sarah')
            ->assertJsonPath('data.amount', '4000.00');
    }

    public function test_user_cannot_view_or_delete_personal_debt_of_another_member(): void
    {
        $family = Family::create(['name' => 'Family A']);

        $alice = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($alice->id, ['role' => 'owner']);
        $aliceToken = $alice->createToken('auth_token')->plainTextToken;

        $bob = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($bob->id, ['role' => 'member']);

        $bobPersonalDebt = Debt::create([
            'family_id' => $family->id,
            'user_id' => $bob->id,
            'person_name' => 'Bob Friend',
            'type' => 'lent',
            'amount' => 100.00,
            'date' => '2026-11-14',
            'visibility' => 'personal',
            'status' => 'pending',
        ]);

        // Alice cannot view Bob's personal debt
        $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->getJson('/api/debt/'.$bobPersonalDebt->id)
            ->assertStatus(404);

        // Alice cannot settle Bob's personal debt
        $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/'.$bobPersonalDebt->id.'/settle')
            ->assertStatus(404);

        // Alice cannot delete Bob's personal debt
        $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson('/api/debt/'.$bobPersonalDebt->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('debts', [
            'id' => $bobPersonalDebt->id,
        ]);
    }

    public function test_any_family_member_can_delete_shared_debt_and_cleans_up_linked_transactions(): void
    {
        $family = Family::create(['name' => 'Family A']);

        $alice = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($alice->id, ['role' => 'owner']);
        $aliceToken = $alice->createToken('auth_token')->plainTextToken;

        $bob = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($bob->id, ['role' => 'member']);
        $bobToken = $bob->createToken('auth_token')->plainTextToken;

        // Bob creates shared debt
        $debtResponse = $this->withToken($bobToken)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Neighbor Ned',
                'type' => 'lent',
                'amount' => 500.00,
                'visibility' => 'shared',
            ]);

        $debtId = $debtResponse->json('data.id');
        $txId = $debtResponse->json('data.transaction_id');

        // Alice deletes Bob's shared debt
        $response = $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $family->id)
            ->deleteJson("/api/debt/{$debtId}");

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Lent record deleted successfully.');

        $this->assertSoftDeleted('debts', ['id' => $debtId]);
        $this->assertSoftDeleted('transactions', ['id' => $txId]);
    }

    public function test_debt_validation_fails_with_invalid_data(): void
    {
        $family = Family::create(['name' => 'Test Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        // Missing required fields
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['person_name', 'type', 'amount']]);

        // Invalid type
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Sam',
                'type' => 'invalid_type',
                'amount' => 100,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['type']]);

        // Amount <= 0
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Sam',
                'type' => 'lent',
                'amount' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['amount']]);
    }

    public function test_debt_save_accepts_unix_timestamps_for_date_and_due_date(): void
    {
        $family = Family::create(['name' => 'Timestamp Debt Family']);

        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice.ts@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $createResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Sam',
                'type' => 'lent',
                'amount' => 500,
                'date' => 1796428800,
                'due_date' => 1799020800,
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.date', 1796428800)
            ->assertJsonPath('data.due_date', 1799020800);

        $debtId = $createResponse->json('data.id');

        // Updating without resending date/due_date should also succeed
        $updateResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Sam Updated',
                'type' => 'lent',
                'amount' => 600,
            ]);

        $updateResponse->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.person_name', 'Sam Updated')
            ->assertJsonPath('data.date', 1796428800)
            ->assertJsonPath('data.due_date', 1799020800);
    }

    public function test_updating_partially_settled_debt_preserves_settlement_records_and_syncs_visibility(): void
    {
        $family = Family::create(['name' => 'Partial Update Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice.partial@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debtId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Bob',
                'type' => 'lent',
                'amount' => 100.00,
                'visibility' => 'shared',
            ])
            ->assertStatus(201)
            ->json('data.id');

        $settleTxId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", [
                'amount' => 40.00,
                'note' => 'First installment',
            ])
            ->assertOk()
            ->json('data.settlement_transaction_id');

        // Edit note and visibility without sending status
        $updateResponse = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Robert',
                'type' => 'lent',
                'amount' => 100.00,
                'note' => 'Updated note',
                'visibility' => 'personal',
            ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.person_name', 'Robert')
            ->assertJsonPath('data.status', 'partially_settled')
            ->assertJsonPath('data.settled_amount', 40)
            ->assertJsonPath('data.remaining_amount', 60)
            ->assertJsonPath('data.settlement_transaction_id', $settleTxId);

        // Partial settlement transaction must remain active and sync visibility
        $this->assertDatabaseHas('transactions', [
            'id' => $settleTxId,
            'amount' => 4000,
            'visibility' => 'personal',
            'deleted_at' => null,
        ]);
        $this->assertCount(1, DebtSettlement::where('debt_id', $debtId)->get());
    }

    public function test_updating_partially_settled_debt_rejects_amount_below_settled_and_type_change(): void
    {
        $family = Family::create(['name' => 'Guard Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice.guard@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debtId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Carol',
                'type' => 'lent',
                'amount' => 100.00,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", ['amount' => 60.00])
            ->assertOk();

        // Lowering amount below settled_amount (50 < 60) must fail with 422
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Carol',
                'type' => 'lent',
                'amount' => 50.00,
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', false);

        // Changing type while settlements exist must fail with 422
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Carol',
                'type' => 'borrowed',
                'amount' => 100.00,
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', false);

        // Reducing amount to exactly settled_amount marks it settled with zero remaining
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Carol',
                'type' => 'lent',
                'amount' => 60.00,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settled_amount', 60)
            ->assertJsonPath('data.remaining_amount', 0);
    }

    public function test_updating_settled_debt_with_multiple_settlements_preserves_totals_and_settles_only_delta(): void
    {
        $family = Family::create(['name' => 'Multi Settlement Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice.multi@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debtId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Dan',
                'type' => 'lent',
                'amount' => 100.00,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", ['amount' => 40.00])
            ->assertOk();

        $lastTxId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", ['amount' => 60.00])
            ->assertOk()
            ->json('data.settlement_transaction_id');

        // Updating note at same amount must NOT overwrite the $60 settlement transaction to $100
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Daniel',
                'type' => 'lent',
                'amount' => 100.00,
                'note' => 'Edited note',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settled_amount', 100)
            ->assertJsonPath('data.remaining_amount', 0);

        $this->assertDatabaseHas('transactions', [
            'id' => $lastTxId,
            'amount' => 6000,
        ]);
        $this->assertSame(10000, (int) DebtSettlement::where('debt_id', $debtId)->sum('amount'));

        // Raising amount without explicit status transitions to partially_settled with no new transaction
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Daniel',
                'type' => 'lent',
                'amount' => 150.00,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_settled')
            ->assertJsonPath('data.settled_amount', 100)
            ->assertJsonPath('data.remaining_amount', 50);

        $this->assertCount(2, DebtSettlement::where('debt_id', $debtId)->get());

        // Explicitly passing status=settled creates a $50 delta settlement (total = $150)
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Daniel',
                'type' => 'lent',
                'amount' => 150.00,
                'status' => 'settled',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settled_amount', 150)
            ->assertJsonPath('data.remaining_amount', 0);

        $settlements = DebtSettlement::where('debt_id', $debtId)->get();
        $this->assertCount(3, $settlements);
        $this->assertSame(15000, (int) $settlements->sum('amount'));
        $this->assertSame(
            15000,
            (int) Transaction::whereIn('id', $settlements->pluck('transaction_id'))->sum('amount')
        );
    }

    public function test_reverting_debt_to_pending_cleans_all_settlements_and_resets_settled_amount(): void
    {
        $family = Family::create(['name' => 'Revert Family']);
        $user = User::create([
            'name' => 'Alice',
            'email' => 'alice.revert@example.com',
            'password' => 'secret123',
        ]);
        $family->users()->attach($user->id, ['role' => 'owner']);
        $token = $user->createToken('auth_token')->plainTextToken;

        $debtId = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Eve',
                'type' => 'borrowed',
                'amount' => 200.00,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $tx1Id = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", ['amount' => 75.00])
            ->assertOk()
            ->json('data.settlement_transaction_id');

        $tx2Id = $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle", ['amount' => 125.00])
            ->assertOk()
            ->json('data.settlement_transaction_id');

        $settlementIds = DebtSettlement::where('debt_id', $debtId)->pluck('id')->all();
        $this->assertCount(2, $settlementIds);

        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson('/api/debt/save', [
                'id' => $debtId,
                'person_name' => 'Eve',
                'type' => 'borrowed',
                'amount' => 200.00,
                'status' => 'pending',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.settled_amount', 0)
            ->assertJsonPath('data.remaining_amount', 200)
            ->assertJsonPath('data.settled_at', null)
            ->assertJsonPath('data.settlement_transaction_id', null);

        $this->assertSoftDeleted('transactions', ['id' => $tx1Id]);
        $this->assertSoftDeleted('transactions', ['id' => $tx2Id]);
        foreach ($settlementIds as $settlementId) {
            $this->assertSoftDeleted('debt_settlements', ['id' => $settlementId]);
        }

        // Re-settling after revert starts fresh from full $200
        $this->withToken($token)
            ->withHeader('X-Family-Id', $family->id)
            ->postJson("/api/debt/{$debtId}/settle")
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settled_amount', 200)
            ->assertJsonPath('data.remaining_amount', 0);
    }

    public function test_debt_save_rejects_other_family_debt_id_and_delete_restore_keeps_settlements_consistent(): void
    {
        $familyA = Family::create(['name' => 'Family A']);
        $familyB = Family::create(['name' => 'Family B']);

        $alice = User::create([
            'name' => 'Alice',
            'email' => 'alice.iso@example.com',
            'password' => 'secret123',
        ]);
        $familyA->users()->attach($alice->id, ['role' => 'owner']);
        $aliceToken = $alice->createToken('auth_token')->plainTextToken;

        $bob = User::create([
            'name' => 'Bob',
            'email' => 'bob.iso@example.com',
            'password' => 'secret123',
        ]);
        $familyB->users()->attach($bob->id, ['role' => 'owner']);
        $bobToken = $bob->createToken('auth_token')->plainTextToken;

        $bobDebtId = $this->withToken($bobToken)
            ->withHeader('X-Family-Id', $familyB->id)
            ->postJson('/api/debt/save', [
                'person_name' => 'Private Person',
                'type' => 'lent',
                'amount' => 300.00,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Switch authenticated user cleanly between requests in the same test process
        $this->app['auth']->forgetGuards();

        // Family A probing Family B's debt id must fail identically to a missing id
        $this->withToken($aliceToken)
            ->withHeader('X-Family-Id', $familyA->id)
            ->postJson('/api/debt/save', [
                'id' => $bobDebtId,
                'person_name' => 'Tampered',
                'type' => 'lent',
                'amount' => 1.00,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['id']]);

        $this->assertDatabaseHas('debts', [
            'id' => $bobDebtId,
            'family_id' => $familyB->id,
            'person_name' => 'Private Person',
            'amount' => 30000,
        ]);

        $this->app['auth']->forgetGuards();

        // Settle Bob's debt partially, delete it, then restore it cleanly
        $settleTxId = $this->withToken($bobToken)
            ->withHeader('X-Family-Id', $familyB->id)
            ->postJson("/api/debt/{$bobDebtId}/settle", ['amount' => 100.00])
            ->assertOk()
            ->json('data.settlement_transaction_id');

        $settlementId = DebtSettlement::where('debt_id', $bobDebtId)->value('id');

        $this->withToken($bobToken)
            ->withHeader('X-Family-Id', $familyB->id)
            ->deleteJson("/api/debt/{$bobDebtId}")
            ->assertOk();

        $this->assertSoftDeleted('debts', ['id' => $bobDebtId]);
        $this->assertSoftDeleted('debt_settlements', ['id' => $settlementId]);
        $this->assertSoftDeleted('transactions', ['id' => $settleTxId]);

        $this->withToken($bobToken)
            ->withHeader('X-Family-Id', $familyB->id)
            ->postJson("/api/debt/{$bobDebtId}/restore")
            ->assertOk();

        $this->assertDatabaseHas('debts', [
            'id' => $bobDebtId,
            'status' => 'partially_settled',
            'settled_amount' => 10000,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('debt_settlements', [
            'id' => $settlementId,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $settleTxId,
            'deleted_at' => null,
        ]);
    }
}
