<?php

namespace App\Models;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $family_id
 * @property int $category_id
 * @property int $amount Minor-unit integer amount
 * @property int|string|null $created_at
 * @property int|string|null $updated_at
 */
#[Fillable([
    'family_id',
    'category_id',
    'amount',
])]
class Budget extends Model
{
    use HasFactory;

    /**
     * Invalidate family cache whenever a budget is created, updated, or deleted.
     */
    protected static function booted(): void
    {
        $bump = static function (self $budget): void {
            if ($budget->family_id) {
                Controller::bumpFamilyCache($budget->family_id);
            }
        };

        static::saved($bump);
        static::deleted($bump);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'created_at' => 'timestamp',
            'updated_at' => 'timestamp',
        ];
    }

    /**
     * Get the family that owns the budget.
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * Get the category for this budget.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
