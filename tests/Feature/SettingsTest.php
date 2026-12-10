<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Family;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected Family $family;

    protected User $owner;

    protected User $member;

    protected string $ownerToken;

    protected string $memberToken;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create([
            'code' => 'USD',
            'name' => 'United States Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        Currency::create([
            'code' => 'EUR',
            'name' => 'Euro',
            'symbol' => '€',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        Currency::create([
            'code' => 'XXX',
            'name' => 'Inactive Currency',
            'symbol' => 'X',
            'decimal_places' => 2,
            'is_active' => false,
        ]);

        $this->family = Family::create([
            'name' => 'Test Family',
            'currency' => 'USD',
        ]);

        $this->owner = User::create([
            'name' => 'Owner User',
            'email' => 'owner@example.com',
            'password' => 'secret123',
        ]);
        $this->family->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->ownerToken = $this->owner->createToken('auth_token')->plainTextToken;

        $this->member = User::create([
            'name' => 'Member User',
            'email' => 'member@example.com',
            'password' => 'secret123',
        ]);
        $this->family->users()->attach($this->member->id, ['role' => 'member']);
        $this->memberToken = $this->member->createToken('auth_token')->plainTextToken;
    }

    public function test_currency_list_requires_authentication_and_family_header(): void
    {
        $this->getJson('/api/currency')->assertStatus(401);

        $this->withToken($this->ownerToken)
            ->getJson('/api/currency')
            ->assertStatus(400);
    }

    public function test_currency_list_returns_only_active_currencies(): void
    {
        $response = $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->getJson('/api/currency');

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonCount(2, 'data.currencies')
            ->assertJsonPath('data.currencies.0.code', 'EUR')
            ->assertJsonPath('data.currencies.1.code', 'USD');
    }

    public function test_owner_can_update_family_currency_and_own_language(): void
    {
        $response = $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'currency' => 'eur',
                'language' => 'hi',
            ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.language', 'hi');

        $this->assertSame('EUR', $this->family->fresh()->currency);
        $this->assertSame('hi', $this->owner->fresh()->language);
        $this->assertSame('en', $this->member->fresh()->language);
    }

    public function test_member_can_update_own_language_without_changing_currency(): void
    {
        $response = $this->withToken($this->memberToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'language' => 'gu',
            ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.language', 'gu');

        $this->assertSame('gu', $this->member->fresh()->language);
        $this->assertSame('en', $this->owner->fresh()->language);
    }

    public function test_member_cannot_update_family_currency(): void
    {
        $response = $this->withToken($this->memberToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'currency' => 'EUR',
                'language' => 'gu',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('status', false);

        $this->assertSame('USD', $this->family->fresh()->currency);
        $this->assertSame('en', $this->member->fresh()->language);
    }

    public function test_settings_update_validates_currency_and_required_fields(): void
    {
        $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [])
            ->assertStatus(422)
            ->assertJsonPath('status', false);

        $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'currency' => 'XXX',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', false);
    }

    public function test_locale_list_returns_all_ten_supported_languages(): void
    {
        $this->getJson('/api/locale')->assertStatus(401);

        $this->withToken($this->ownerToken)
            ->getJson('/api/locale')
            ->assertStatus(400);

        $response = $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->getJson('/api/locale');

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonCount(10, 'data.locales')
            ->assertJsonPath('data.locales.0.code', 'en')
            ->assertJsonPath('data.locales.0.name', 'English')
            ->assertJsonPath('data.locales.6.code', 'ar')
            ->assertJsonPath('data.locales.6.is_rtl', true);
    }

    public function test_settings_rejects_unsupported_language_code(): void
    {
        $this->withToken($this->ownerToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'language' => 'de',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['language']);
    }

    public function test_accept_language_header_and_user_language_localize_responses_errors_and_validation(): void
    {
        // 1. Unauthenticated login error localized via Accept-Language header (hi-IN -> hi)
        $this->withHeader('Accept-Language', 'hi-IN,hi;q=0.9')
            ->postJson('/api/login', [
                'email' => 'nobody@example.com',
                'password' => 'wrongpass',
            ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'अमान्य क्रेडेंशियल।');

        // 2. Validation message localized via Accept-Language header (ar -> ar)
        $this->withHeader('Accept-Language', 'ar')
            ->postJson('/api/login', [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'فشل التحقق.');

        $this->flushHeaders();

        // 3. Authenticated user saved language ('gu') applies automatically without Accept-Language header
        $this->withToken($this->memberToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'language' => 'gu',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'સેટિંગ્સ સફળતાપૂર્વક અપડેટ થયા.');

        auth()->forgetGuards();

        $this->withToken($this->memberToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('message', 'ડેશબોર્ડ ડેટા સફળતાપૂર્વક પ્રાપ્ત થયો.');

        // 4. Member attempting owner-only currency change gets localized 403 in their language ('gu')
        $this->withToken($this->memberToken)
            ->withHeader('X-Family-Id', $this->family->id)
            ->postJson('/api/settings', [
                'currency' => 'EUR',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'ફક્ત પરિવારના માલિક જ પરિવારનું ચલણ બદલી શકે છે.');
    }
}
