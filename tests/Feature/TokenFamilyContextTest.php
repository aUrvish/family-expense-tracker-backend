<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenFamilyContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_and_login_bind_family_id_to_token_for_headerless_requests(): void
    {
        $regRes = $this->postJson('/api/register', [
            'name' => 'Anita',
            'email' => 'anita.token@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'family_name' => 'Primary Family',
        ])->assertStatus(201);

        $regToken = $regRes->json('data.access_token');
        $familyId = $regRes->json('data.families.0.id');

        $this->assertDatabaseHas('personal_access_tokens', [
            'family_id' => $familyId,
        ]);

        // Works without X-Family-Id header
        $this->withToken($regToken)
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('status', true);

        // Login also binds family_id to the new token
        $loginRes = $this->postJson('/api/login', [
            'email' => 'anita.token@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $loginToken = $loginRes->json('data.access_token');

        $this->withToken($loginToken)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyId);
    }

    public function test_multiple_tokens_for_same_user_can_bind_to_different_families_independently(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $familyA = Family::create(['name' => 'Family A', 'currency' => 'USD']);
        $familyB = Family::create(['name' => 'Family B', 'currency' => 'INR']);

        $familyA->users()->attach($user->id, ['role' => 'owner']);
        $familyB->users()->attach($user->id, ['role' => 'member']);

        // Login two tokens (both default to Family A), then switch MCP token to Family B
        $mobileToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk()->json('data.access_token');

        $mcpToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk()->json('data.access_token');

        $this->withToken($mcpToken)
            ->postJson('/api/families/switch', ['family_id' => $familyB->id])
            ->assertOk();

        $this->app['auth']->forgetGuards();

        // Each token resolves its own bound family without X-Family-Id
        $this->withToken($mobileToken)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyA->id);

        $this->app['auth']->forgetGuards();

        $this->withToken($mcpToken)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyB->id);

        $this->app['auth']->forgetGuards();

        // X-Family-Id header is ignored; token's bound family remains active
        $this->withToken($mobileToken)
            ->withHeader('X-Family-Id', $familyB->id)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyA->id);
    }

    public function test_token_without_family_id_and_without_header_returns_400(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('unbound')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/dashboard')
            ->assertStatus(400);
    }

    public function test_switch_family_updates_only_current_token_and_rejects_non_member_family(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $familyA = Family::create(['name' => 'Family A', 'currency' => 'USD']);
        $familyB = Family::create(['name' => 'Family B', 'currency' => 'INR']);
        $otherFamily = Family::create(['name' => 'Other Family', 'currency' => 'USD']);

        $familyA->users()->attach($user->id, ['role' => 'owner']);
        $familyB->users()->attach($user->id, ['role' => 'member']);

        $mobileToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk()->json('data.access_token');

        $mcpToken = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk()->json('data.access_token');

        // Switching mobile token to Family B succeeds without X-Family-Id
        $this->withToken($mobileToken)
            ->postJson('/api/families/switch', ['family_id' => $familyB->id])
            ->assertOk()
            ->assertJsonPath('data.family.id', $familyB->id)
            ->assertJsonPath('data.family.role', 'member');

        $this->app['auth']->forgetGuards();

        // Mobile token now resolves Family B without header
        $this->withToken($mobileToken)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyB->id);

        $this->app['auth']->forgetGuards();

        // MCP token remains bound to Family A
        $this->withToken($mcpToken)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $familyA->id);

        $this->app['auth']->forgetGuards();

        // Switching to a family the user does not belong to returns 403
        $this->withToken($mobileToken)
            ->postJson('/api/families/switch', ['family_id' => $otherFamily->id])
            ->assertStatus(403);
    }

    public function test_creating_a_family_binds_current_token_to_new_family(): void
    {
        $regRes = $this->postJson('/api/register', [
            'name' => 'Dev',
            'email' => 'dev.switch@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'family_name' => 'First Family',
        ])->assertStatus(201);

        $token = $regRes->json('data.access_token');

        $createRes = $this->withToken($token)
            ->postJson('/api/families', [
                'name' => 'Second Family',
            ])
            ->assertStatus(201);

        $secondFamilyId = $createRes->json('data.family.id');

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.user.family.id', $secondFamilyId);
    }
}
