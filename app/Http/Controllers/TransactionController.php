<?php

namespace App\Http\Controllers;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Budget;
use App\Models\Family;
use App\Models\Transaction;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class TransactionController extends Controller
{
    /**
     * Display a listing of transactions.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $query = Transaction::query()
                ->where('family_id', $familyId)
                ->visibleTo($user)
                ->with(['category', 'user']);

            $historyDays = tenant()?->planLimit('history_days');

            if ($historyDays !== null) {
                $query->where('date', '>=', now()->subDays($historyDays)->startOfDay());
            }

            // Filter by type ('expense' or 'income')
            if ($request->filled('type') && in_array($request->input('type'), ['expense', 'income'])) {
                $query->where('type', $request->input('type'));
            }

            // Filter by user_id (family member)
            if ($request->filled('user_id')) {
                $query->where('user_id', $request->input('user_id'));
            }

            // Filter by category_id
            if ($request->filled('category_id')) {
                $query->where('category_id', $request->input('category_id'));
            }

            // Filter by visibility ('shared' or 'personal')
            if ($request->filled('visibility') && in_array($request->input('visibility'), ['shared', 'personal'])) {
                $query->where('visibility', $request->input('visibility'));
            }

            // Filter by date range
            if ($request->filled('start_date')) {
                $query->whereDate('date', '>=', $this->parseDate($request->input('start_date'))->toDateString());
            }

            if ($request->filled('end_date')) {
                $query->whereDate('date', '<=', $this->parseDate($request->input('end_date'))->toDateString());
            }

            // Filter by month and year
            if ($request->filled('month')) {
                $query->whereMonth('date', $request->input('month'));
            }

            if ($request->filled('year')) {
                $query->whereYear('date', $request->input('year'));
            }

            // Search in note
            if ($request->filled('search')) {
                $query->where('note', 'like', '%'.$request->input('search').'%');
            }

            $query->orderByDesc('date')->orderByDesc('id');

            $transactions = $query->paginate($request->integer('per_page', 15));
            $transactions->through(fn ($tx) => $this->formatTransaction($tx));

            return $this->successResponse($transactions, __('Transactions retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch transactions failed');
        }
    }

    /**
     * Create or update a transaction (expense or income).
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $validator = Validator::make($request->all(), [
                'id' => ['nullable', 'integer', 'exists:transactions,id'],
                'type' => ['required', 'string', Rule::in(['expense', 'income'])],
                'amount' => ['required', 'numeric', 'gt:0'],
                'category_id' => [
                    'required',
                    'integer',
                    Rule::exists('categories', 'id')->where(function ($query) use ($familyId, $request) {
                        $query->whereNull('deleted_at')
                            ->where(function ($q) use ($familyId) {
                                $q->whereNull('family_id')->orWhere('family_id', $familyId);
                            });

                        if (in_array($request->input('type'), ['expense', 'income'], true)) {
                            $query->where('type', $request->input('type'));
                        }
                    }),
                ],
                'date' => ['nullable'],
                'note' => ['nullable', 'string', 'max:255'],
                'payment_method' => ['nullable', 'string', 'max:50'],
                'visibility' => ['nullable', 'string', Rule::in(['shared', 'personal'])],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $validated = $validator->validated();
            $user = $request->user();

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

            $date = $request->filled('date')
                ? $this->parseDate($request->input('date'))->toDateTimeString()
                : now()->toDateTimeString();

            $minorAmount = $currencyService->toMinorUnits($validated['amount'], $currency);

            // Update existing transaction if 'id' is provided
            if (! empty($validated['id'])) {
                $transaction = Transaction::where('family_id', $familyId)->find($validated['id']);

                if (! $transaction) {
                    return $this->errorResponse(__('Transaction not found.'), 404);
                }

                if ($transaction->visibility === 'personal' && $transaction->user_id !== $user->id) {
                    return $this->errorResponse(__('Transaction not found.'), 404);
                }

                $transaction->update([
                    'category_id' => $validated['category_id'],
                    'type' => $validated['type'],
                    'amount' => $minorAmount,
                    'date' => $request->filled('date') ? $date : ($transaction->date ? $this->parseDate($transaction->date)->toDateTimeString() : $date),
                    'note' => $validated['note'] ?? null,
                    'payment_method' => $validated['payment_method'] ?? null,
                    'visibility' => $validated['visibility'] ?? $transaction->visibility,
                ]);

                $updated = $transaction->fresh()->load(['category', 'user']);
                FamilyCache::bump($familyId);
                $this->notifyBudgetThresholdIfNeeded($updated, $familyId);

                return $this->successResponse(
                    $this->formatTransaction($updated),
                    $validated['type'] === 'income' ? __('Income updated successfully.') : __('Expense updated successfully.'),
                    200
                );
            }

            // Otherwise, create new transaction
            $transaction = Transaction::create([
                'family_id' => $familyId,
                'user_id' => $user->id,
                'category_id' => $validated['category_id'],
                'type' => $validated['type'],
                'amount' => $minorAmount,
                'date' => $date,
                'note' => $validated['note'] ?? null,
                'payment_method' => $validated['payment_method'] ?? null,
                'visibility' => $validated['visibility'] ?? 'shared',
            ]);

            $transaction->load(['category', 'user']);
            FamilyCache::bump($familyId);
            $formatted = $this->formatTransaction($transaction);

            if ($transaction->visibility === 'shared') {
                $this->notifySharedTransaction($transaction, $formatted['display']['formatted'] ?? (string) $formatted['amount'], $familyId, $user->id);
                $this->notifyBudgetThresholdIfNeeded($transaction, $familyId);
            }

            return $this->successResponse(
                $formatted,
                $validated['type'] === 'income' ? __('Income added successfully.') : __('Expense added successfully.'),
                201
            );
        } catch (Throwable $e) {
            return $this->handleException($e, 'Save transaction failed');
        }
    }

    /**
     * Display the specified transaction.
     */
    public function show(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $transaction = Transaction::where('family_id', $familyId)
                ->visibleTo($user)
                ->with(['category', 'user'])
                ->find($id);

            if (! $transaction) {
                return $this->errorResponse(__('Transaction not found.'), 404);
            }

            return $this->successResponse($this->formatTransaction($transaction), __('Transaction retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Show transaction failed');
        }
    }

    /**
     * Remove the specified transaction from storage.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $transaction = Transaction::where('family_id', $familyId)->find($id);

            if (! $transaction) {
                return $this->errorResponse(__('Transaction not found.'), 404);
            }

            // Personal transactions can only be deleted by their creator
            if ($transaction->visibility === 'personal' && $transaction->user_id !== $user->id) {
                return $this->errorResponse(__('Transaction not found.'), 404);
            }

            $type = $transaction->type;
            $transaction->delete();
            FamilyCache::bump($familyId);

            return $this->successResponse(null, $type === 'income' ? __('Income deleted successfully.') : __('Expense deleted successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Delete transaction failed');
        }
    }

    /**
     * Restore the specified soft-deleted transaction.
     */
    public function restore(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $transaction = Transaction::onlyTrashed()->where('family_id', $familyId)->find($id);

            if (! $transaction) {
                return $this->errorResponse(__('Transaction not found.'), 404);
            }

            // Personal transactions can only be restored by their creator
            if ($transaction->visibility === 'personal' && $transaction->user_id !== $user->id) {
                return $this->errorResponse(__('Transaction not found.'), 404);
            }

            $transaction->restore();
            FamilyCache::bump($familyId);

            return $this->successResponse(null, $transaction->type === 'income' ? __('Income restored successfully.') : __('Expense restored successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Restore transaction failed');
        }
    }

    /**
     * Format a transaction model into an array with currency display metadata.
     *
     * @return array<string, mixed>
     */
    protected function formatTransaction(Transaction $transaction): array
    {
        $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
        $currencyService = app(CurrencyService::class);
        $minorAmount = (int) $transaction->amount;

        $data = $transaction->toArray();
        $data['amount'] = $currencyService->formatMajorAmount($minorAmount, $currency);
        $data['currency'] = $currency;
        $data['display'] = $currencyService->formatMinorUnits($minorAmount, $currency);

        return $data;
    }

    /**
     * Notify other family members who opted into family spend alerts.
     */
    protected function notifySharedTransaction(Transaction $transaction, string $formattedAmount, string $familyId, int $creatorId): void
    {
        $family = Family::find($familyId);

        if (! $family) {
            return;
        }

        $recipientIds = $family->users()
            ->where('users.id', '!=', $creatorId)
            ->where('users.family_spend_alerts', true)
            ->pluck('users.id')
            ->all();

        if ($recipientIds === []) {
            return;
        }

        $actorName = $transaction->user?->name ?? 'A family member';
        $categoryName = $transaction->category?->name ?? ucfirst($transaction->type);

        SendFcmNotificationJob::sendToUsers(
            $recipientIds,
            $family->name,
            "{$actorName} added {$formattedAmount} ({$categoryName})",
            [
                'type' => 'family_spend',
                'screen' => 'TransactionDetail',
                'transaction_id' => (string) $transaction->id,
            ]
        );
    }

    /**
     * Notify family members when a shared expense pushes a category budget near or over its limit.
     */
    protected function notifyBudgetThresholdIfNeeded(Transaction $transaction, string $familyId): void
    {
        if ($transaction->type !== 'expense' || $transaction->visibility !== 'shared' || ! $transaction->category_id) {
            return;
        }

        $budget = Budget::where('family_id', $familyId)
            ->where('category_id', $transaction->category_id)
            ->first();

        if (! $budget || (int) $budget->amount <= 0) {
            return;
        }

        $txDate = $this->parseDate($transaction->date);

        $spentMinor = (int) Transaction::where('family_id', $familyId)
            ->where('visibility', 'shared')
            ->where('type', 'expense')
            ->where('category_id', $transaction->category_id)
            ->whereYear('date', $txDate->year)
            ->whereMonth('date', $txDate->month)
            ->sum('amount');

        $budgetMinor = (int) $budget->amount;
        $percentage = ($spentMinor / $budgetMinor) * 100;

        if ($percentage < 90) {
            return;
        }

        $family = Family::find($familyId);

        if (! $family) {
            return;
        }

        $recipientIds = $family->users()
            ->where('users.budget_alerts', true)
            ->pluck('users.id')
            ->all();

        if ($recipientIds === []) {
            return;
        }

        $categoryName = $transaction->category?->name ?? 'Category';
        $statusText = $spentMinor > $budgetMinor
            ? "{$categoryName} budget exceeded (".round($percentage).'%)'
            : "{$categoryName} budget reached ".round($percentage).'%';

        SendFcmNotificationJob::sendToUsers(
            $recipientIds,
            'Budget Alert',
            $statusText,
            [
                'type' => 'budget_alert',
                'screen' => 'Budgets',
            ]
        );
    }
}
