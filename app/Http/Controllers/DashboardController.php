<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CreditDebitService;
use App\Services\CurrencyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class DashboardController extends Controller
{
    /**
     * Display the consolidated dashboard data for household and personal spending.
     * All transactions are converted on-the-fly using the exchange rate of their individual transaction dates.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();
            $currency = tenant('currency') ?: config('app.base_currency', 'USD');
            $currencyService = app(CurrencyService::class);
            $decimals = $currencyService->getCurrencyModel($currency)?->decimal_places ?? 2;

            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);
            $monthName = Carbon::createFromDate($year, $month, 1)->format('F');

            // Helper to convert transactions by their individual transaction dates
            $convertTransactionsTotal = function ($txs) use ($currencyService, $currency, $decimals): array {
                $totalCents = 0;
                foreach ($txs as $tx) {
                    $c = (int) round(((float) $tx->amount) * 100);
                    $txDate = $this->parseDate($tx->date);
                    $totalCents += $currencyService->convert($c, $currency, $txDate);
                }

                $units = round($totalCents / (10 ** $decimals), $decimals);

                return [
                    'amount' => $units,
                    'cents' => $totalCents,
                    'display' => $currencyService->formatConverted($totalCents, $currency),
                ];
            };

            // 1. Household shared spend for the given month (converting each on its date)
            $householdTxs = Transaction::where('family_id', $familyId)
                ->where('visibility', 'shared')
                ->where('type', 'expense')
                ->whereYear('date', $year)
                ->whereMonth('date', $month)
                ->get(['amount', 'date']);

            $household = $convertTransactionsTotal($householdTxs);

            // 2. Household spend by member
            $membersSpend = [];
            $familyMembers = tenant()->users()->get();

            foreach ($familyMembers as $member) {
                $memberTxs = Transaction::where('family_id', $familyId)
                    ->where('user_id', $member->id)
                    ->where('visibility', 'shared')
                    ->where('type', 'expense')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->get(['amount', 'date']);

                $spend = $convertTransactionsTotal($memberTxs);
                $isCurrentUser = $member->id === $user->id;

                $membersSpend[] = [
                    'user_id' => $member->id,
                    'name' => $member->name,
                    'display_name' => $isCurrentUser ? 'You' : $member->name,
                    'avatar_initial' => strtoupper(substr($member->name, 0, 1)),
                    'is_current_user' => $isCurrentUser,
                    'amount' => $spend['amount'],
                    'display' => $spend['display'],
                ];
            }

            usort($membersSpend, function ($a, $b) {
                if ($a['is_current_user']) {
                    return -1;
                }
                if ($b['is_current_user']) {
                    return 1;
                }

                return $b['amount'] <=> $a['amount'];
            });

            // 3. Personal spend for the current user (converting each on its date)
            $personalTxs = Transaction::where('family_id', $familyId)
                ->where('user_id', $user->id)
                ->where('visibility', 'personal')
                ->where('type', 'expense')
                ->whereYear('date', $year)
                ->whereMonth('date', $month)
                ->get(['amount', 'date']);

            $personal = $convertTransactionsTotal($personalTxs);

            // Helper to format a recent transaction
            $formatRecent = function ($tx) use ($currencyService, $currency): array {
                $cents = (int) round((float) $tx->amount * 100);
                $date = $tx->date ? $this->parseDate($tx->date) : now();

                return [
                    'id' => $tx->id,
                    'type' => $tx->type,
                    'title' => $tx->note ?: ($tx->category?->name ?? ucfirst($tx->type)),
                    'note' => $tx->note,
                    'amount' => (float) $tx->amount,
                    'display' => $currencyService->formatWithDisplay($cents, $currency, $date),
                    'date' => $tx->date,
                    'created_at' => $tx->created_at,
                    'user_name' => $tx->user?->name,
                    'category' => $tx->category,
                ];
            };

            // 4. Recent transactions (both expense and income, latest 10)
            $recentHouseholdTransactions = Transaction::where('family_id', $familyId)
                ->where('visibility', 'shared')
                ->with(['category', 'user'])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map($formatRecent);

            $recentPersonalTransactions = Transaction::where('family_id', $familyId)
                ->where('user_id', $user->id)
                ->where('visibility', 'personal')
                ->with(['category'])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map($formatRecent);

            $householdData = [
                'total_spend' => $household['amount'],
                'display' => $household['display'],
                'credit_debit' => app(CreditDebitService::class)->calculateForFamily($familyId, currency: $currency),
                'members' => $membersSpend,
                'recent_transactions' => $recentHouseholdTransactions,
            ];

            // 5. Household fixed budget summary (omitted when no budget is configured)
            $totalBudgetBase = (float) Budget::where('family_id', $familyId)->sum('amount');

            if ($totalBudgetBase > 0) {
                $budgetDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();
                $budgetCents = (int) round($totalBudgetBase * 100);
                $convertedBudgetCents = $currencyService->convert($budgetCents, $currency, $budgetDate);
                $totalBudget = round($convertedBudgetCents / (10 ** $decimals), $decimals);
                $remaining = max(0.0, round($totalBudget - $household['amount'], $decimals));
                $remainingCents = max(0, $convertedBudgetCents - $household['cents']);
                $percentage = $totalBudget > 0 ? round(($household['amount'] / $totalBudget) * 100, 2) : 0.0;
                $status = $household['amount'] > $totalBudget ? 'over' : ($percentage >= 90 ? 'near_limit' : 'on_track');

                $householdData['budget'] = [
                    'total_budget' => $totalBudget,
                    'remaining' => $remaining,
                    'percentage' => $percentage,
                    'status' => $status,
                    'display' => [
                        'total_budget' => $currencyService->formatConverted($convertedBudgetCents, $currency),
                        'remaining' => $currencyService->formatConverted($remainingCents, $currency),
                    ],
                ];
            }

            $data = [
                'month' => $monthName,
                'currency' => $currency,
                'household' => $householdData,
                'personal' => [
                    'total_spend' => $personal['amount'],
                    'display' => $personal['display'],
                    'recent_transactions' => $recentPersonalTransactions,
                ],
            ];

            return $this->successResponse($data, __('Dashboard data retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch dashboard data failed');
        }
    }
}
