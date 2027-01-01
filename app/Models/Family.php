<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Models\Tenant;

/**
 * Family tenant model representing a family unit within the application.
 *
 * Each family acts as an isolated tenant holding member users, transactions,
 * debts, and budgets.
 *
 * @property string $id Unique UUID string identifying the family tenant
 * @property string $name Display name of the family
 * @property string $currency Preferred family currency code
 * @property string $plan Subscription plan ('free', 'pro', or 'max')
 * @property int|null $member_limit_override Optional manual member limit override
 * @property int|null $recurring_limit_override Optional manual active recurring transaction limit override
 * @property int|null $history_days_override Optional manual ledger history days override
 * @property array<string, mixed>|null $data Additional tenant attributes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, User> $users
 * @property-read Collection<int, Transaction> $transactions
 * @property-read Collection<int, Debt> $debts
 * @property-read Collection<int, Budget> $budgets
 */
class Family extends Tenant
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'families';

    /**
     * Columns stored as real database columns.
     * Any other attribute is saved in the package's JSON `data` column.
     *
     * @return array<int, string>
     */
    public static function getCustomColumns(): array
    {
        return [
            'id',
            'name',
            'currency',
            'plan',
            'member_limit_override',
            'recurring_limit_override',
            'history_days_override',
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'member_limit_override' => 'integer',
            'recurring_limit_override' => 'integer',
            'history_days_override' => 'integer',
        ];
    }

    /**
     * Determine whether the given user falls within this family's active member limit (oldest joined first).
     */
    public function isUserWithinMemberLimit(int $userId): bool
    {
        $limit = $this->planLimit('member_limit');

        if ($limit === null) {
            return true;
        }

        $allowedUserIds = $this->users()
            ->orderBy('family_user.created_at')
            ->orderBy('family_user.id')
            ->limit($limit)
            ->pluck('users.id')
            ->all();

        return in_array($userId, $allowedUserIds, true);
    }

    /**
     * Get a plan limit for this family (database override first, then plan config; null = unlimited).
     */
    public function planLimit(string $key): ?int
    {
        $override = $this->{"{$key}_override"};

        if ($override !== null) {
            return (int) $override;
        }

        $plan = $this->plan ?: 'free';
        $limits = config("revenuecat.plans.{$plan}", config('revenuecat.plans.free'));

        return isset($limits[$key]) ? (int) $limits[$key] : null;
    }

    /**
     * Get the effective currency code for this family.
     */
    public function effectiveCurrency(): string
    {
        return strtoupper($this->currency ?: 'USD');
    }

    /**
     * Get the users that belong to this family.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'family_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Get the transactions for this family.
     *
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get the debts for this family.
     *
     * @return HasMany<Debt, $this>
     */
    public function debts(): HasMany
    {
        return $this->hasMany(Debt::class);
    }

    /**
     * Get the budgets for this family.
     *
     * @return HasMany<Budget, $this>
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    /**
     * Get the invitations for this family.
     *
     * @return HasMany<FamilyInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(FamilyInvitation::class);
    }
}
