<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CreditDebitService;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);
            $monthName = Carbon::createFromDate($year, $month, 1)->format('F');

            $cacheKey = FamilyCache::key($familyId, "dashboard:u{$user->id}:{$year}-{$month}");

            $data = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($familyId, $user, $currency, $currencyService, $month, $year, $monthName): array {
                $formatSummary = function (int $totalMinor) use ($currencyService, $currency): array {
                    return [
                        'amount' => $currencyService->toMajorUnits($totalMinor, $currency),
                        'minor' => $totalMinor,
                        'display' => $currencyService->formatMinorUnits($totalMinor, $currency),
                    ];
                };

                // 1. Household shared spend & income for the given month
                $householdMinor = (int) Transaction::where('family_id', $familyId)
                    ->where('visibility', 'shared')
                    ->where('type', 'expense')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->sum('amount');

                $household = $formatSummary($householdMinor);

                $householdIncomeStats = Transaction::where('family_id', $familyId)
                    ->where('visibility', 'shared')
                    ->where('type', 'income')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->selectRaw('COALESCE(SUM(amount), 0) as total, COUNT(*) as sources_count')
                    ->first();

                $householdIncomeMinor = (int) ($householdIncomeStats->total ?? 0);
                $householdIncomeSources = (int) ($householdIncomeStats->sources_count ?? 0);
                $householdIncome = $formatSummary($householdIncomeMinor);
                $householdBalanceMinor = $householdIncomeMinor - $householdMinor;
                $householdBalance = $formatSummary($householdBalanceMinor);
                $householdBalancePct = $householdIncomeMinor > 0
                    ? round(($householdBalanceMinor / $householdIncomeMinor) * 100, 2)
                    : 0.0;

                // 2. Household spend by member (single grouped SQL query)
                $memberTotals = Transaction::where('family_id', $familyId)
                    ->where('visibility', 'shared')
                    ->where('type', 'expense')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->groupBy('user_id')
                    ->selectRaw('user_id, SUM(amount) as total')
                    ->pluck('total', 'user_id');

                $membersSpend = [];
                $familyMembers = tenant()->users()->get();

                foreach ($familyMembers as $member) {
                    $spend = $formatSummary((int) ($memberTotals[$member->id] ?? 0));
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

                // 3. Personal spend & income for the current user
                $personalMinor = (int) Transaction::where('family_id', $familyId)
                    ->where('user_id', $user->id)
                    ->where('visibility', 'personal')
                    ->where('type', 'expense')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->sum('amount');

                $personal = $formatSummary($personalMinor);

                $personalIncomeStats = Transaction::where('family_id', $familyId)
                    ->where('user_id', $user->id)
                    ->where('visibility', 'personal')
                    ->where('type', 'income')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->selectRaw('COALESCE(SUM(amount), 0) as total, COUNT(*) as sources_count')
                    ->first();

                $personalIncomeMinor = (int) ($personalIncomeStats->total ?? 0);
                $personalIncomeSources = (int) ($personalIncomeStats->sources_count ?? 0);
                $personalIncome = $formatSummary($personalIncomeMinor);
                $personalBalanceMinor = $personalIncomeMinor - $personalMinor;
                $personalBalance = $formatSummary($personalBalanceMinor);
                $personalBalancePct = $personalIncomeMinor > 0
                    ? round(($personalBalanceMinor / $personalIncomeMinor) * 100, 2)
                    : 0.0;

                // Helper to format a recent transaction
                $formatRecent = function ($tx) use ($currencyService, $currency): array {
                    $minorAmount = (int) $tx->amount;

                    return [
                        'id' => $tx->id,
                        'type' => $tx->type,
                        'title' => $tx->note ?: ($tx->category?->name ?? ucfirst($tx->type)),
                        'note' => $tx->note,
                        'amount' => $currencyService->toMajorUnits($minorAmount, $currency),
                        'display' => $currencyService->formatMinorUnits($minorAmount, $currency),
                        'date' => $tx->date,
                        'created_at' => $tx->created_at,
                        'user_name' => $tx->user?->name,
                        'category' => $tx->category?->toArray(),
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
                    ->map($formatRecent)
                    ->values()
                    ->all();

                $recentPersonalTransactions = Transaction::where('family_id', $familyId)
                    ->where('user_id', $user->id)
                    ->where('visibility', 'personal')
                    ->with(['category', 'user'])
                    ->orderByDesc('date')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get()
                    ->map($formatRecent)
                    ->values()
                    ->all();

                $householdData = [
                    'total_spend' => $household['amount'],
                    'display' => $household['display'],
                    'total_income' => $householdIncome['amount'],
                    'income_display' => $householdIncome['display'],
                    'income_sources_count' => $householdIncomeSources,
                    'balance' => $householdBalance['amount'],
                    'balance_display' => $householdBalance['display'],
                    'balance_percentage' => $householdBalancePct,
                    'credit_debit' => app(CreditDebitService::class)->calculateForFamily($familyId, currency: $currency),
                    'members' => $membersSpend,
                    'recent_transactions' => $recentHouseholdTransactions,
                ];

                // 5. Household fixed budget summary (omitted when no budget is configured)
                $totalBudgetMinor = (int) Budget::where('family_id', $familyId)->sum('amount');

                if ($totalBudgetMinor > 0) {
                    $totalBudget = $currencyService->toMajorUnits($totalBudgetMinor, $currency);
                    $remainingMinor = max(0, $totalBudgetMinor - $household['minor']);
                    $remaining = $currencyService->toMajorUnits($remainingMinor, $currency);
                    $percentage = $totalBudgetMinor > 0 ? round(($household['minor'] / $totalBudgetMinor) * 100, 2) : 0.0;
                    $status = $household['minor'] > $totalBudgetMinor ? 'over' : ($percentage >= 90 ? 'near_limit' : 'on_track');

                    $householdData['budget'] = [
                        'total_budget' => $totalBudget,
                        'remaining' => $remaining,
                        'percentage' => $percentage,
                        'status' => $status,
                        'display' => [
                            'total_budget' => $currencyService->formatMinorUnits($totalBudgetMinor, $currency),
                            'remaining' => $currencyService->formatMinorUnits($remainingMinor, $currency),
                        ],
                    ];
                }

                return [
                    'month' => $monthName,
                    'currency' => $currency,
                    'household' => $householdData,
                    'personal' => [
                        'total_spend' => $personal['amount'],
                        'display' => $personal['display'],
                        'total_income' => $personalIncome['amount'],
                        'income_display' => $personalIncome['display'],
                        'income_sources_count' => $personalIncomeSources,
                        'balance' => $personalBalance['amount'],
                        'balance_display' => $personalBalance['display'],
                        'balance_percentage' => $personalBalancePct,
                        'credit_debit' => app(CreditDebitService::class)->calculateForFamily($familyId, 'personal', $user->id, $currency),
                        'recent_transactions' => $recentPersonalTransactions,
                    ],
                ];
            });

            return $this->successResponse($data, __('Dashboard data retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch dashboard data failed');
        }
    }
}
