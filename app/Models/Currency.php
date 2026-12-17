<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Currency model representing supported ISO 4217 currencies.
 *
 * @property int $id
 * @property string $code ISO 4217 currency code (e.g. USD, EUR, JPY)
 * @property string $name Full currency name (e.g. US Dollar)
 * @property string $symbol Currency symbol (e.g. $, €, ¥)
 * @property int $decimal_places Decimal places used by the currency (e.g. 2 for USD, 0 for JPY, 3 for KWD)
 * @property bool $is_active Whether the currency is active and selectable in settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'code',
    'name',
    'symbol',
    'decimal_places',
    'is_active',
])]
class Currency extends Model
{
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decimal_places' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Clear cached currency lookups when currency records change.
     */
    protected static function booted(): void
    {
        $clear = static function (self $currency): void {
            Cache::forget('currencies:active');

            if ($currency->code) {
                Cache::forget('currency:'.strtoupper(trim((string) $currency->code)));
            }

            $originalCode = $currency->getOriginal('code');
            if ($originalCode && $originalCode !== $currency->code) {
                Cache::forget('currency:'.strtoupper(trim((string) $originalCode)));
            }
        };

        static::saved($clear);
        static::deleted($clear);
    }

    /**
     * Scope query to active currencies only.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
