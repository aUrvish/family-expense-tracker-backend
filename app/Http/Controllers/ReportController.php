<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportController extends Controller
{
    /**
     * Display report analytics including monthly spend, comparison, weekly breakdown, and category distribution.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();
            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);

            $validator = Validator::make($request->all(), [
                'scope' => ['nullable', 'string', 'in:household,personal'],
                'visibility' => ['nullable', 'string', 'in:all,shared,personal'],
                'week' => ['nullable', 'integer', 'between:1,4'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $scope = $request->input('scope', 'household');
            $isPersonal = $scope === 'personal';
            $visibility = $isPersonal ? $request->input('visibility', 'all') : 'shared';
            $week = $request->filled('week') ? $request->integer('week') : null;

            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);
            $weekKey = $week ?? 'all';
            $userScopeKey = $isPersonal ? "u{$user->id}" : 'shared';
            $cacheKey = FamilyCache::key($familyId, "reports:{$scope}:{$visibility}:{$userScopeKey}:{$year}-{$month}:w{$weekKey}");

            $data = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($familyId, $user, $month, $year, $isPersonal, $visibility, $week, $currency, $currencyService): array {
                // 1. Base query for active household / personal expenses
                $baseQuery = Transaction::where('family_id', $familyId)
                    ->where('type', 'expense');

                $historyDays = tenant()?->planLimit('history_days');

                if ($historyDays !== null) {
                    $baseQuery->where('date', '>=', now()->subDays($historyDays)->startOfDay());
                }

                if ($isPersonal) {
                    $baseQuery->where('user_id', $user->id);

                    if ($visibility !== 'all') {
                        $baseQuery->where('visibility', $visibility);
                    }
                } else {
                    $baseQuery->where('visibility', 'shared');
                }

                // 2. Monthly transactions with categories
                $transactions = (clone $baseQuery)
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->with('category')
                    ->get();

                $totalMinor = 0;
                $visibleMinor = 0;
                $hiddenMinor = 0;
                $categoryTotalMinor = 0;
                $categoryGroups = [];
                $weeklyMinor = [1 => 0, 2 => 0, 3 => 0, 4 => 0];

                foreach ($transactions as $tx) {
                    $minorAmount = (int) $tx->amount;
                    $txDate = $this->parseDate($tx->date);
                    $totalMinor += $minorAmount;

                    if ($isPersonal && $visibility === 'all') {
                        if ($tx->visibility === 'personal') {
                            $hiddenMinor += $minorAmount;
                        } else {
                            $visibleMinor += $minorAmount;
                        }
                    }

                    // Weekly bucket (Week 1: 1-7, Week 2: 8-14, Week 3: 15-21, Week 4: 22+)
                    $day = $txDate->day;
                    $weekIndex = $day <= 7 ? 1 : ($day <= 14 ? 2 : ($day <= 21 ? 3 : 4));
                    $weeklyMinor[$weekIndex] += $minorAmount;

                    // Category grouping (filtered by week if selected)
                    if ($week === null || $weekIndex === $week) {
                        $categoryTotalMinor += $minorAmount;
                        $category = $tx->category;
                        $categoryId = $category?->id ?? 0;
                        if (! isset($categoryGroups[$categoryId])) {
                            $categoryGroups[$categoryId] = [
                                'id' => $categoryId,
                                'name' => $category?->name ?? 'Other',
                                'slug' => $category?->slug ?? 'other',
                                'color' => $category?->color ?? '#6B7280',
                                'minor' => 0,
                            ];
                        }
                        $categoryGroups[$categoryId]['minor'] += $minorAmount;
                    }
                }

                // 3. Category distribution
                $byCategory = collect($categoryGroups)->map(function ($cat) use ($categoryTotalMinor, $currencyService, $currency) {
                    $amount = $currencyService->toMajorUnits($cat['minor'], $currency);

                    return [
                        'id' => $cat['id'],
                        'name' => $cat['name'],
                        'slug' => $cat['slug'],
                        'color' => $cat['color'],
                        'amount' => $amount,
                        'display' => $currencyService->formatMinorUnits($cat['minor'], $currency),
                        'percentage' => $categoryTotalMinor > 0 ? round(($cat['minor'] / $categoryTotalMinor) * 100, 2) : 0.0,
                    ];
                })->sortByDesc('amount')->values()->all();

                // 4. Weekly breakdown
                $weeklyBreakdown = [
                    ['label' => 'Week 1', 'percentage' => $totalMinor > 0 ? round(($weeklyMinor[1] / $totalMinor) * 100, 2) : 0.0],
                    ['label' => 'Week 2', 'percentage' => $totalMinor > 0 ? round(($weeklyMinor[2] / $totalMinor) * 100, 2) : 0.0],
                    ['label' => 'Week 3', 'percentage' => $totalMinor > 0 ? round(($weeklyMinor[3] / $totalMinor) * 100, 2) : 0.0],
                    ['label' => 'Week 4', 'percentage' => $totalMinor > 0 ? round(($weeklyMinor[4] / $totalMinor) * 100, 2) : 0.0],
                ];

                // 5. Previous month comparison
                $prevDate = Carbon::createFromDate($year, $month, 1)->subMonth();
                $prevMinor = (int) (clone $baseQuery)
                    ->whereYear('date', $prevDate->year)
                    ->whereMonth('date', $prevDate->month)
                    ->sum('amount');

                $comparison = [
                    'previous_month' => $prevDate->format('F'),
                    'previous_total' => $currencyService->toMajorUnits($prevMinor, $currency),
                    'display' => $currencyService->formatMinorUnits($prevMinor, $currency),
                ];

                $totalSpend = $currencyService->toMajorUnits($totalMinor, $currency);

                $data = [
                    'month' => Carbon::createFromDate($year, $month, 1)->format('F'),
                    'year' => $year,
                    'scope' => $isPersonal ? 'personal' : 'household',
                    'currency' => $currency,
                    'total_spend' => $totalSpend,
                    'display' => $currencyService->formatMinorUnits($totalMinor, $currency),
                    'comparison' => $comparison,
                    'weekly_breakdown' => $weeklyBreakdown,
                    'by_category' => $byCategory,
                ];

                if ($isPersonal) {
                    $data['visibility'] = $visibility;

                    if ($visibility === 'all') {
                        $data['visibility_breakdown'] = [
                            'visible' => [
                                'amount' => $currencyService->toMajorUnits($visibleMinor, $currency),
                                'display' => $currencyService->formatMinorUnits($visibleMinor, $currency),
                                'percentage' => $totalMinor > 0 ? round(($visibleMinor / $totalMinor) * 100, 2) : 0.0,
                            ],
                            'hidden' => [
                                'amount' => $currencyService->toMajorUnits($hiddenMinor, $currency),
                                'display' => $currencyService->formatMinorUnits($hiddenMinor, $currency),
                                'percentage' => $totalMinor > 0 ? round(($hiddenMinor / $totalMinor) * 100, 2) : 0.0,
                            ],
                        ];
                    }
                }

                return $data;
            });

            return $this->successResponse($data, __('Report retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch report failed');
        }
    }

    /**
     * Export report data as a downloadable CSV with converted amounts and currency context.
     */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();
            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);

            $validator = Validator::make($request->all(), [
                'scope' => ['nullable', 'string', 'in:household,personal'],
                'visibility' => ['nullable', 'string', 'in:all,shared,personal'],
                'week' => ['nullable', 'integer', 'between:1,4'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $scope = $request->input('scope', 'household');
            $isPersonal = $scope === 'personal';
            $visibility = $isPersonal ? $request->input('visibility', 'all') : 'shared';
            $week = $request->filled('week') ? $request->integer('week') : null;

            $monthName = Carbon::createFromDate($year, $month, 1)->format('F');

            $query = Transaction::where('family_id', $familyId)
                ->where('type', 'expense')
                ->whereYear('date', $year)
                ->whereMonth('date', $month)
                ->with(['category', 'user'])
                ->orderBy('date');

            $historyDays = tenant()?->planLimit('history_days');

            if ($historyDays !== null) {
                $query->where('date', '>=', now()->subDays($historyDays)->startOfDay());
            }

            if ($isPersonal) {
                $query->where('user_id', $user->id);

                if ($visibility !== 'all') {
                    $query->where('visibility', $visibility);
                }
            } else {
                $query->where('visibility', 'shared');
            }

            $transactions = $query->get();

            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            $fileName = "report-{$monthName}-{$year}.csv";

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            ];

            $callback = function () use ($transactions, $currencyService, $currency) {
                $file = fopen('php://output', 'w');
                fputcsv($file, [
                    'ID',
                    'Date',
                    'Category',
                    'Type',
                    'Amount',
                    'Currency',
                    'Formatted',
                    'Note',
                    'Visibility',
                    'User',
                ]);

                foreach ($transactions as $tx) {
                    $minorAmount = (int) $tx->amount;
                    $display = $currencyService->formatMinorUnits($minorAmount, $currency);

                    fputcsv($file, [
                        $tx->id,
                        $tx->date,
                        $tx->category?->name ?? 'Expense',
                        $tx->type,
                        $currencyService->formatMajorAmount($minorAmount, $currency),
                        $currency,
                        $display['formatted'],
                        $tx->note ?? '',
                        $tx->visibility,
                        $tx->user?->name ?? '',
                    ]);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (Throwable $e) {
            return $this->handleException($e, 'Export report failed');
        }
    }

    /**
     * Display v2 report analytics with income/balance summary, member breakdown, and category/source distribution.
     */
    public function v2(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            // 1. Validate query filters
            $validator = Validator::make($request->all(), [
                'month' => ['nullable', 'integer', 'between:1,12'],
                'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
                'scope' => ['nullable', 'string', 'in:household,personal'],
                'type' => ['nullable', 'string', 'in:expense,income'],
                'visibility' => ['nullable', 'string', 'in:all,shared,personal'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $user = $request->user();
            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);
            $scope = $request->input('scope', 'household');
            $isPersonal = $scope === 'personal';
            $type = $request->input('type', 'expense');
            $visibility = $isPersonal ? $request->input('visibility', 'all') : 'shared';

            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            $userScopeKey = $isPersonal ? "u{$user->id}" : 'shared';
            $cacheKey = FamilyCache::key($familyId, "reports_v2:{$scope}:{$type}:{$visibility}:{$userScopeKey}:{$year}-{$month}");

            $data = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($familyId, $user, $month, $year, $scope, $isPersonal, $type, $visibility, $currency, $currencyService): array {
                // 2. Fetch all matching transactions for the month (respecting scope and visibility)
                $baseQuery = Transaction::where('family_id', $familyId)
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month);

                if ($isPersonal) {
                    $baseQuery->where('user_id', $user->id);

                    if ($visibility !== 'all') {
                        $baseQuery->where('visibility', $visibility);
                    }
                } else {
                    $baseQuery->where('visibility', 'shared');
                }

                $transactions = $baseQuery->with(['category', 'user'])->get();

                // 3. Calculate monthly income, spend, balance, and group active type by category & member
                $incomeMinor = 0;
                $spendMinor = 0;
                $entriesCount = 0;
                $categoryGroups = [];
                $memberMinor = [];

                foreach ($transactions as $tx) {
                    $minor = (int) $tx->amount;

                    if ($tx->type === 'income') {
                        $incomeMinor += $minor;
                    } else {
                        $spendMinor += $minor;
                    }

                    if ($tx->type !== $type) {
                        continue;
                    }

                    $entriesCount++;

                    $category = $tx->category;
                    $categoryId = $category?->id ?? 0;

                    if (! isset($categoryGroups[$categoryId])) {
                        $categoryGroups[$categoryId] = [
                            'id' => $categoryId,
                            'name' => $category?->name ?? 'Other',
                            'slug' => $category?->slug ?? 'other',
                            'color' => $category?->color ?? '#6B7280',
                            'minor' => 0,
                        ];
                    }

                    $categoryGroups[$categoryId]['minor'] += $minor;
                    $memberMinor[$tx->user_id] = ($memberMinor[$tx->user_id] ?? 0) + $minor;
                }

                // 4. Build summary card metrics (balance left, saved %, daily average)
                $balanceMinor = $incomeMinor - $spendMinor;
                $savedPercentage = $incomeMinor > 0 ? round(($balanceMinor / $incomeMinor) * 100, 2) : 0.0;

                $monthDate = Carbon::createFromDate($year, $month, 1);
                $daysElapsed = ($year === now()->year && $month === now()->month)
                    ? now()->day
                    : $monthDate->daysInMonth;
                $dailyAverageMinor = $daysElapsed > 0 ? (int) round($spendMinor / $daysElapsed) : 0;

                $activeMinor = $type === 'income' ? $incomeMinor : $spendMinor;

                // 5. Build category/source breakdown sorted highest first
                $byCategory = collect($categoryGroups)->map(function (array $cat) use ($activeMinor, $currencyService, $currency): array {
                    return [
                        'id' => $cat['id'],
                        'name' => $cat['name'],
                        'slug' => $cat['slug'],
                        'color' => $cat['color'],
                        'amount' => $currencyService->toMajorUnits($cat['minor'], $currency),
                        'display' => $currencyService->formatMinorUnits($cat['minor'], $currency),
                        'percentage' => $activeMinor > 0 ? round(($cat['minor'] / $activeMinor) * 100, 2) : 0.0,
                    ];
                })->sortByDesc('amount')->values()->all();

                // 6. Build member breakdown for household scope (current user first, others descending)
                $byMember = [];

                if (! $isPersonal) {
                    foreach (tenant()->users()->get() as $member) {
                        $minor = (int) ($memberMinor[$member->id] ?? 0);
                        $isCurrentUser = $member->id === $user->id;

                        $byMember[] = [
                            'user_id' => $member->id,
                            'name' => $member->name,
                            'display_name' => $isCurrentUser ? 'You' : $member->name,
                            'avatar_initial' => strtoupper(substr($member->name, 0, 1)),
                            'is_current_user' => $isCurrentUser,
                            'amount' => $currencyService->toMajorUnits($minor, $currency),
                            'display' => $currencyService->formatMinorUnits($minor, $currency),
                            'percentage' => $activeMinor > 0 ? round(($minor / $activeMinor) * 100, 2) : 0.0,
                        ];
                    }

                    usort($byMember, function (array $a, array $b): int {
                        if ($a['is_current_user']) {
                            return -1;
                        }
                        if ($b['is_current_user']) {
                            return 1;
                        }

                        return $b['amount'] <=> $a['amount'];
                    });
                }

                return [
                    'month' => $monthDate->format('F'),
                    'year' => $year,
                    'scope' => $scope,
                    'type' => $type,
                    'currency' => $currency,
                    'summary' => [
                        'total_income' => $currencyService->toMajorUnits($incomeMinor, $currency),
                        'income_display' => $currencyService->formatMinorUnits($incomeMinor, $currency),
                        'total_spend' => $currencyService->toMajorUnits($spendMinor, $currency),
                        'spend_display' => $currencyService->formatMinorUnits($spendMinor, $currency),
                        'balance' => $currencyService->toMajorUnits($balanceMinor, $currency),
                        'balance_display' => $currencyService->formatMinorUnits($balanceMinor, $currency),
                        'saved_percentage' => $savedPercentage,
                        'entries_count' => $entriesCount,
                        'daily_average' => $currencyService->toMajorUnits($dailyAverageMinor, $currency),
                        'daily_average_display' => $currencyService->formatMinorUnits($dailyAverageMinor, $currency),
                        'date_range_label' => "{$monthDate->format('M')} 1 - {$daysElapsed}",
                    ],
                    'biggest_category' => $byCategory[0] ?? null,
                    'by_member' => $byMember,
                    'by_category' => $byCategory,
                ];
            });

            return $this->successResponse($data, __('Report retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch v2 report failed');
        }
    }
}
