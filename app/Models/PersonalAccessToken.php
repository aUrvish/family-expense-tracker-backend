<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Custom Sanctum token storing the active family context per token/device/MCP client.
 *
 * @property string|null $family_id
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'token',
        'abilities',
        'expires_at',
        'family_id',
    ];

    /**
     * Automatically bind new tokens to the user's first family if not explicitly set.
     */
    protected static function booted(): void
    {
        static::creating(function (self $token): void {
            if ($token->family_id === null && $token->tokenable instanceof User) {
                $token->family_id = $token->tokenable->families()->value('families.id');
            }
        });
    }

    /**
     * Get the active family bound to this token.
     *
     * @return BelongsTo<Family, $this>
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }
}
