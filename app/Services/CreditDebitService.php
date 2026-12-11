<?php

namespace App\Services;

use App\Models\Debt;

class CreditDebitService
{
    /**
     * Calculate unsettled credit (you will get) and debit (you will give) totals for a family.
     *
     * @return array{
     *     you_will_get: int|float,
     *     you_will_give: int|float,
     *     display: array{you_will_get: array<string, mixed>, you_will_give: array<string, mixed>}
     * }
     */
    public function calculateForFamily(
        string $familyId,
        string $visibility = 'shared',
        ?int $userId = null,
        ?string $currency = null
    ): array {
        $resolvedCurrency = strtoupper((string) ($currency ?: (tenant('currency') ?: 'USD')));
        $currencyService = app(CurrencyService::class);

        $query = Debt::where('family_id', $familyId)
            ->where('visibility', $visibility)
            ->where('status', '!=', 'settled');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $debts = $query->get(['type', 'amount', 'settled_amount', 'status']);

        $getMinor = 0;
        $giveMinor = 0;

        foreach ($debts as $debt) {
            $remainingMinor = $debt->remaining_amount;
            if ($remainingMinor <= 0) {
                continue;
            }

            if ($debt->type === 'lent') {
                $getMinor += $remainingMinor;
            } elseif ($debt->type === 'borrowed') {
                $giveMinor += $remainingMinor;
            }
        }

        return [
            'you_will_get' => $currencyService->toMajorUnits($getMinor, $resolvedCurrency),
            'you_will_give' => $currencyService->toMajorUnits($giveMinor, $resolvedCurrency),
            'display' => [
                'you_will_get' => $currencyService->formatMinorUnits($getMinor, $resolvedCurrency),
                'you_will_give' => $currencyService->formatMinorUnits($giveMinor, $resolvedCurrency),
            ],
        ];
    }
}
