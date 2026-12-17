<?php

namespace App\Services;

use App\Models\Currency;
use Illuminate\Support\Facades\Cache;

/**
 * Handles currency precision validation, minor-unit conversion (BIGINT storage), and UI formatting.
 *
 * Examples:
 * - INR (2 decimals): 1500.50 <-> 150050
 * - JPY (0 decimals): 1500    <-> 1500
 * - KWD (3 decimals): 10.125  <-> 10125
 */
class CurrencyService
{
    /**
     * In-memory cache for currency models to prevent redundant queries during request lifecycle.
     *
     * @var array<string, Currency>
     */
    protected array $currencyCache = [];

    /**
     * Check that a major-unit input does not exceed the currency's allowed decimal places.
     *
     * Example: INR allows "1500.50" (true) but rejects "1500.555" (false); JPY rejects "1500.5" (false).
     */
    public function hasValidPrecision(mixed $amount, string $currency): bool
    {
        if (! is_numeric($amount)) {
            return false;
        }

        $normalized = is_float($amount)
            ? rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.')
            : trim((string) $amount);

        if (! preg_match('/^-?\d+(?:\.(\d+))?$/', $normalized, $matches)) {
            return false;
        }

        $decimals = $this->getCurrencyModel($currency)?->decimal_places ?? 2;
        $fraction = $matches[1] ?? '';

        return strlen($fraction) <= $decimals;
    }

    /**
     * Convert a major-unit input to integer minor units for BIGINT database storage.
     *
     * Example: toMinorUnits("1500.50", "INR") => 150050; toMinorUnits("10.125", "KWD") => 10125.
     */
    public function toMinorUnits(string|int|float $amount, string $currency): int
    {
        $decimals = $this->getCurrencyModel($currency)?->decimal_places ?? 2;
        $normalized = is_float($amount)
            ? rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.')
            : trim((string) $amount);
        if ($normalized === '-0') {
            $normalized = '0';
        }

        $negative = str_starts_with($normalized, '-');
        if ($negative) {
            $normalized = substr($normalized, 1);
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $whole = $whole === '' ? '0' : ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }

        if ($decimals === 0) {
            $minor = (int) $whole;
        } else {
            $paddedFraction = substr(str_pad($fraction, $decimals, '0', STR_PAD_RIGHT), 0, $decimals);
            $minor = (int) ($whole.$paddedFraction);
        }

        return $negative ? -$minor : $minor;
    }

    /**
     * Convert stored minor units to a plain number for summary totals and charts.
     *
     * Example: toMajorUnits(150050, "INR") => 1500.5; toMajorUnits(1500, "JPY") => 1500.
     */
    public function toMajorUnits(int $minorUnits, string $currency): int|float
    {
        $decimals = $this->getCurrencyModel($currency)?->decimal_places ?? 2;

        if ($decimals === 0) {
            return $minorUnits;
        }

        return round($minorUnits / (10 ** $decimals), $decimals);
    }

    /**
     * Convert stored minor units to a fixed-decimal string (preserves trailing zeros).
     *
     * Example: formatMajorAmount(150050, "INR") => "1500.50"; formatMajorAmount(1500, "JPY") => "1500".
     */
    public function formatMajorAmount(int $minorUnits, string $currency): string
    {
        $decimals = $this->getCurrencyModel($currency)?->decimal_places ?? 2;
        $negative = $minorUnits < 0;
        $abs = (string) abs($minorUnits);

        if ($decimals === 0) {
            return ($negative ? '-' : '').$abs;
        }

        $padded = str_pad($abs, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -$decimals);
        $fraction = substr($padded, -$decimals);

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }

    /**
     * Build the UI `display` object from stored minor units.
     *
     * Example: formatMinorUnits(150050, "INR") => ['amount_minor' => 150050, 'amount_cents' => 150050, 'currency' => 'INR', 'symbol' => '₹', 'formatted' => '₹1,500.50'].
     *
     * @return array{amount_minor: int, amount_cents: int, currency: string, symbol: string, formatted: string}
     */
    public function formatMinorUnits(int $minorUnits, string $currency): array
    {
        $currency = strtoupper(trim($currency));
        $currencyModel = $this->getCurrencyModel($currency);

        $decimals = $currencyModel ? $currencyModel->decimal_places : 2;
        $symbol = $currencyModel ? $currencyModel->symbol : '$';

        $units = $minorUnits / (10 ** $decimals);
        $formattedNumber = number_format($units, $decimals);

        $formatted = (mb_strlen($symbol) > 1 && ! str_ends_with($symbol, '$'))
            ? "{$symbol} {$formattedNumber}"
            : "{$symbol}{$formattedNumber}";

        return [
            'amount_minor' => $minorUnits,
            'amount_cents' => $minorUnits,
            'currency' => $currency,
            'symbol' => $symbol,
            'formatted' => $formatted,
        ];
    }

    /**
     * Retrieve and memoize a Currency model by its ISO code.
     */
    public function getCurrencyModel(string $code): ?Currency
    {
        $code = strtoupper(trim($code));

        if (! isset($this->currencyCache[$code])) {
            $cacheKey = "currency:{$code}";
            $currency = Cache::get($cacheKey);

            if (! $currency instanceof Currency) {
                $currency = Currency::where('code', $code)->first();

                if ($currency) {
                    Cache::put($cacheKey, $currency, now()->addHours(24));
                }
            }

            if ($currency) {
                $this->currencyCache[$code] = $currency;
            } else {
                return null;
            }
        }

        return $this->currencyCache[$code];
    }
}
