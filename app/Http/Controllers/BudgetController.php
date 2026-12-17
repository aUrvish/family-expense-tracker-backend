<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Transaction;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class BudgetController extends Controller
{
    /**
     * Display a listing of category budgets and overall household budget summary.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $month = $request->integer('month', now()->month);
            $year = $request->integer('year', now()->year);

            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            $cacheKey = FamilyCache::key($familyId, "budgets:{$year}-{$month}");

            $data = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($familyId, $month, $year, $currency, $currencyService): array {
                // 1. Fetch fixed category budgets for active household (stored in family currency minor units)
                $budgets = Budget::where('family_id', $familyId)
                    ->with(['category'])
                    ->get();

                // 2. Aggregate shared expenses directly in SQL in minor units
                $expenses = Transaction::where('family_id', $familyId)
                    ->where('visibility', 'shared')
                    ->where('type', 'expense')
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->groupBy('category_id')
                    ->selectRaw('category_id, SUM(amount) as total')
                    ->pluck('total', 'category_id');

                // 3. Format category budgets
                $categories = $budgets->map(function ($budget) use ($expenses, $currencyService, $currency) {
                    $spentMinor = (int) ($expenses[$budget->category_id] ?? 0);
                    $budgetMinor = (int) $budget->amount;
                    $remainingMinor = max(0, $budgetMinor - $spentMinor);
                    $overMinor = max(0, $spentMinor - $budgetMinor);

                    $percentage = $budgetMinor > 0 ? round(($spentMinor / $budgetMinor) * 100, 2) : 0.0;
                    $status = $spentMinor > $budgetMinor ? 'over' : ($percentage >= 90 ? 'near_limit' : 'on_track');

                    return [
                        'id' => $budget->id,
                        'category_id' => $budget->category_id,
                        'category' => $budget->category?->toArray(),
                        'budget' => $currencyService->toMajorUnits($budgetMinor, $currency),
                        'spent' => $currencyService->toMajorUnits($spentMinor, $currency),
                        'remaining' => $currencyService->toMajorUnits($remainingMinor, $currency),
                        'percentage' => $percentage,
                        'status' => $status,
                        'over_amount' => $currencyService->toMajorUnits($overMinor, $currency),
                        'display' => [
                            'budget' => $currencyService->formatMinorUnits($budgetMinor, $currency),
                            'spent' => $currencyService->formatMinorUnits($spentMinor, $currency),
                            'remaining' => $currencyService->formatMinorUnits($remainingMinor, $currency),
                        ],
                    ];
                });

                // 4. Overall household budget summary
                $totalBudgetMinor = (int) $budgets->sum('amount');
                $totalSpentMinor = (int) $expenses->sum();
                $remainingMinor = max(0, $totalBudgetMinor - $totalSpentMinor);
                $overMinor = max(0, $totalSpentMinor - $totalBudgetMinor);

                $percentage = $totalBudgetMinor > 0 ? round(($totalSpentMinor / $totalBudgetMinor) * 100, 2) : 0.0;

                return [
                    'month' => Carbon::createFromDate($year, $month, 1)->format('F'),
                    'year' => $year,
                    'currency' => $currency,
                    'summary' => [
                        'total_budget' => $currencyService->toMajorUnits($totalBudgetMinor, $currency),
                        'total_spent' => $currencyService->toMajorUnits($totalSpentMinor, $currency),
                        'remaining_budget' => $currencyService->toMajorUnits($remainingMinor, $currency),
                        'over_amount' => $currencyService->toMajorUnits($overMinor, $currency),
                        'percentage' => $percentage,
                        'status' => $totalSpentMinor > $totalBudgetMinor ? 'over' : ($percentage >= 90 ? 'near_limit' : 'on_track'),
                        'display' => [
                            'total_budget' => $currencyService->formatMinorUnits($totalBudgetMinor, $currency),
                            'total_spent' => $currencyService->formatMinorUnits($totalSpentMinor, $currency),
                            'remaining_budget' => $currencyService->formatMinorUnits($remainingMinor, $currency),
                        ],
                    ],
                    'by_category' => $categories->values()->all(),
                ];
            });

            return $this->successResponse($data, __('Budgets retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch budgets failed');
        }
    }

    /**
     * Create or update a category budget.
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $validator = Validator::make($request->all(), [
                'id' => ['nullable', 'integer', 'exists:budgets,id'],
                'category_id' => [
                    'required',
                    'integer',
                    Rule::exists('categories', 'id')->where(function ($query) use ($familyId) {
                        $query->whereNull('deleted_at')
                            ->where('type', 'expense')
                            ->where(function ($q) use ($familyId) {
                                $q->whereNull('family_id')->orWhere('family_id', $familyId);
                            });
                    }),
                ],
                'amount' => ['required', 'numeric', 'gt:0'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $validated = $validator->validated();
            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            if (! $currencyService->hasValidPrecision($request->input('amount'), $currency)) {
                $decimals = $currencyService->getCurrencyModel($currency)?->decimal_places ?? 2;

                return $this->errorResponse(__('Validation failed.'), 422, [
                    'amount' => [$decimals === 0
                        ? __('The :attribute must be a whole number for :currency.', ['attribute' => 'amount', 'currency' => $currency])
                        : __('The :attribute may not have more than :decimals decimal places for :currency.', ['attribute' => 'amount', 'decimals' => $decimals, 'currency' => $currency])],
                ]);
            }

            $minorAmount = $currencyService->toMinorUnits($validated['amount'], $currency);

            if (! empty($validated['id'])) {
                $budget = Budget::where('family_id', $familyId)->find($validated['id']);

                if (! $budget) {
                    return $this->errorResponse(__('Budget record not found.'), 404);
                }

                $budget->update([
                    'category_id' => $validated['category_id'],
                    'amount' => $minorAmount,
                ]);

                $budgetData = $budget->fresh(['category'])->toArray();
                FamilyCache::bump($familyId);
                $budgetData['amount'] = $currencyService->formatMajorAmount((int) $budget->amount, $currency);
                $budgetData['currency'] = $currency;
                $budgetData['display'] = $currencyService->formatMinorUnits((int) $budget->amount, $currency);

                return $this->successResponse(
                    $budgetData,
                    __('Budget updated successfully.'),
                    200
                );
            }

            $budget = Budget::updateOrCreate(
                [
                    'family_id' => $familyId,
                    'category_id' => $validated['category_id'],
                ],
                [
                    'amount' => $minorAmount,
                ]
            );

            $budgetData = $budget->fresh(['category'])->toArray();
            FamilyCache::bump($familyId);
            $budgetData['amount'] = $currencyService->formatMajorAmount((int) $budget->amount, $currency);
            $budgetData['currency'] = $currency;
            $budgetData['display'] = $currencyService->formatMinorUnits((int) $budget->amount, $currency);

            return $this->successResponse(
                $budgetData,
                __('Budget saved successfully.'),
                201
            );
        } catch (Throwable $e) {
            return $this->handleException($e, 'Save budget failed');
        }
    }

    /**
     * Delete a category budget.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $budget = Budget::where('family_id', $familyId)->find($id);

            if (! $budget) {
                return $this->errorResponse(__('Budget record not found.'), 404);
            }

            $budget->delete();
            FamilyCache::bump($familyId);

            return $this->successResponse(null, __('Budget deleted successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Delete budget failed');
        }
    }
}
