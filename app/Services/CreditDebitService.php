<?php

namespace App\Services;

use App\Models\Debt;
use Carbon\Carbon;

class CreditDebitService
{
    /**
     * Calculate unsettled credit (you will get) and debit (you will give) totals for a family.
     *
     * @return array{
     *     you_will_get: float,
     *     you_will_give: float,
     *     display: array{you_will_get: array<string, mixed>, you_will_give: array<string, mixed>}
     * }
     */
    public function calculateForFamily(
        string $familyId,
        string $visibility = 'shared',
        ?int $userId = null,
        ?string $currency = null
    ): array {
        $resolvedCurrency = $currency ?: (tenant('currency') ?: (string) config('app.base_currency', 'USD'));
        $currencyService = app(CurrencyService::class);
        $decimals = $currencyService->getCurrencyModel($resolvedCurrency)?->decimal_places ?? 2;

        $query = Debt::where('family_id', $familyId)
            ->where('visibility', $visibility)
            ->where('status', '!=', 'settled');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $debts = $query->get(['type', 'amount', 'settled_amount', 'status', 'date']);

        $getCents = 0;
        $giveCents = 0;

        foreach ($debts as $debt) {
            $remaining = $debt->remaining_amount;
            if ($remaining <= 0) {
                continue;
            }

            $cents = (int) round($remaining * 100);
            $debtDate = Carbon::parse($debt->date ?? now());
            $convertedCents = $currencyService->convert($cents, $resolvedCurrency, $debtDate);

            if ($debt->type === 'lent') {
                $getCents += $convertedCents;
            } elseif ($debt->type === 'borrowed') {
                $giveCents += $convertedCents;
            }
        }

        return [
            'you_will_get' => round($getCents / (10 ** $decimals), $decimals),
            'you_will_give' => round($giveCents / (10 ** $decimals), $decimals),
            'display' => [
                'you_will_get' => $currencyService->formatConverted($getCents, $resolvedCurrency),
                'you_will_give' => $currencyService->formatConverted($giveCents, $resolvedCurrency),
            ],
        ];
    }
}
