<?php

namespace App\Http\Controllers;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtSettlement;
use App\Models\Family;
use App\Models\Transaction;
use App\Services\CurrencyService;
use App\Services\FamilyCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class DebtController extends Controller
{
    /**
     * Display a listing of debts (credit/debit).
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $query = Debt::query()
                ->where('family_id', $familyId)
                ->visibleTo($user)
                ->with(['user', 'transaction', 'settlementTransaction', 'settlements.transaction']);

            // Filter by type ('lent' or 'borrowed')
            if ($request->filled('type') && in_array($request->input('type'), ['lent', 'borrowed'])) {
                $query->where('type', $request->input('type'));
            }

            // Filter by status ('pending', 'partially_settled', 'settled')
            if ($request->filled('status') && in_array($request->input('status'), ['pending', 'partially_settled', 'settled'])) {
                $query->where('status', $request->input('status'));
            }

            // Filter by visibility ('shared' or 'personal')
            if ($request->filled('visibility') && in_array($request->input('visibility'), ['shared', 'personal'])) {
                $query->where('visibility', $request->input('visibility'));
            }

            // Search in person_name or note
            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('person_name', 'like', '%'.$search.'%')
                        ->orWhere('note', 'like', '%'.$search.'%');
                });
            }

            // Filter by date range
            if ($request->filled('start_date')) {
                $query->whereDate('date', '>=', $this->parseDate($request->input('start_date'))->toDateString());
            }

            if ($request->filled('end_date')) {
                $query->whereDate('date', '<=', $this->parseDate($request->input('end_date'))->toDateString());
            }

            // Filter by due_date
            if ($request->filled('due_date')) {
                $query->whereDate('due_date', $this->parseDate($request->input('due_date'))->toDateString());
            }

            $query->orderByDesc('date')->orderByDesc('id');

            $debts = $query->paginate($request->integer('per_page', 15));
            $debts->through(fn ($debt) => $this->formatDebt($debt));

            return $this->successResponse($debts, __('Debts retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch debts failed');
        }
    }

    /**
     * Create or update a debt (lent or borrowed).
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $validator = Validator::make($request->all(), [
                'id' => [
                    'nullable',
                    'integer',
                    Rule::exists('debts', 'id')->where(function ($query) use ($familyId) {
                        $query->where('family_id', $familyId)->whereNull('deleted_at');
                    }),
                ],
                'person_name' => ['required', 'string', 'max:255'],
                'type' => ['required', 'string', Rule::in(['lent', 'borrowed'])],
                'amount' => ['required', 'numeric', 'gt:0'],
                'date' => ['nullable'],
                'due_date' => ['nullable'],
                'note' => ['nullable', 'string', 'max:255'],
                'visibility' => ['nullable', 'string', Rule::in(['shared', 'personal'])],
                'status' => ['nullable', 'string', Rule::in(['pending', 'settled'])],
                'category_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('categories', 'id')->where(function ($query) use ($familyId) {
                        $query->whereNull('deleted_at')
                            ->where(function ($q) use ($familyId) {
                                $q->whereNull('family_id')->orWhere('family_id', $familyId);
                            });
                    }),
                ],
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

            $minorAmount = $currencyService->toMinorUnits($validated['amount'], $currency);

            $response = DB::transaction(function () use ($validated, $familyId, $user, $request, $currency, $currencyService, $minorAmount) {
                if (! empty($validated['id'])) {
                    $debt = Debt::where('family_id', $familyId)->lockForUpdate()->find($validated['id']);

                    if (! $debt || ($debt->visibility === 'personal' && $debt->user_id !== $user->id)) {
                        return $this->errorResponse(__('Debt record not found.'), 404);
                    }
                } else {
                    $debt = new Debt([
                        'family_id' => $familyId,
                        'user_id' => $user->id,
                    ]);
                }

                $isNew = ! $debt->exists;
                $type = $validated['type'];
                $personName = $validated['person_name'];
                $note = $validated['note'] ?? null;
                $date = $request->filled('date')
                    ? $this->parseDate($request->input('date'))->toDateString()
                    : ($debt->exists ? $this->parseDate($debt->date)->toDateString() : now()->toDateString());

                $dueDate = array_key_exists('due_date', $validated)
                    ? ($request->filled('due_date') ? $this->parseDate($request->input('due_date'))->toDateString() : null)
                    : ($debt->exists && $debt->due_date ? $this->parseDate($debt->due_date)->toDateString() : null);

                $visibility = $validated['visibility'] ?? ($debt->visibility ?? 'shared');
                $existingStatus = $debt->exists ? $debt->status : 'pending';
                $requestedStatus = $validated['status'] ?? null;
                $status = $requestedStatus ?? $existingStatus;
                $existingSettledMinor = $debt->exists ? (int) $debt->settled_amount : 0;
                $existingSettlements = $debt->exists ? $debt->settlements()->with('transaction')->get() : collect();
                $hasSettlementRecords = $existingSettlements->isNotEmpty();

                if ($debt->exists && $status !== 'pending' && ($hasSettlementRecords || $existingStatus === 'partially_settled')) {
                    if ($debt->type !== $type) {
                        return $this->errorResponse(
                            __('Cannot change debt type while settlements exist. Revert the debt to pending first.'),
                            422
                        );
                    }

                    if ($existingSettledMinor > 0 && $minorAmount < $existingSettledMinor) {
                        $settledFormatted = $currencyService->formatMajorAmount($existingSettledMinor, $currency);

                        return $this->errorResponse(
                            __('Debt amount cannot be less than already settled amount of :amount.', ['amount' => $settledFormatted]),
                            422
                        );
                    }
                }

                $categoryId = $validated['category_id']
                    ?? ($debt->exists ? ($debt->transaction?->category_id ?? Category::where('slug', 'others')->value('id')) : Category::where('slug', 'others')->value('id'));

                // 1. Initial Transaction (Lent => expense, Borrowed => income)
                $initialAction = $type === 'lent' ? 'Lent to' : 'Borrowed from';
                $initialNote = $note ? "{$initialAction} {$personName}: {$note}" : "{$initialAction} {$personName}";

                $initialTx = Transaction::updateOrCreate(
                    ['id' => $debt->transaction_id],
                    [
                        'family_id' => $familyId,
                        'user_id' => $debt->user_id ?? $user->id,
                        'category_id' => $categoryId,
                        'type' => $type === 'lent' ? 'expense' : 'income',
                        'amount' => $minorAmount,
                        'date' => $date,
                        'note' => $initialNote,
                        'visibility' => $visibility,
                    ]
                );

                // 2. Settlement Transaction(s) (Lent => income, Borrowed => expense)
                $settlementTxId = null;
                $settledAt = null;
                $settledAmount = 0;

                if ($status === 'pending') {
                    foreach ($existingSettlements as $settlement) {
                        $settlement->transaction?->delete();
                        $settlement->delete();
                    }

                    if ($debt->exists && $debt->settlement_transaction_id) {
                        $debt->settlementTransaction()->first()?->delete();
                    }
                } elseif ($status === 'partially_settled') {
                    foreach ($existingSettlements as $settlement) {
                        if ($settlement->transaction && $settlement->transaction->visibility !== $visibility) {
                            $settlement->transaction->update(['visibility' => $visibility]);
                        }
                    }

                    if ($debt->settlementTransaction && $debt->settlementTransaction->visibility !== $visibility) {
                        $debt->settlementTransaction->update(['visibility' => $visibility]);
                    }

                    $settlementTxId = $debt->settlement_transaction_id;
                    $settledAmount = $existingSettledMinor;

                    if ($minorAmount <= $existingSettledMinor && $existingSettledMinor > 0) {
                        $status = 'settled';
                        $settledAt = $debt->settled_at ?? now();
                    } else {
                        $settledAt = $debt->settled_at;
                    }
                } elseif ($status === 'settled') {
                    $settleAction = $type === 'lent' ? 'Received from' : 'Paid to';
                    $settleNote = $note ? "Settled: {$settleAction} {$personName}: {$note}" : "Settled: {$settleAction} {$personName}";

                    if ($hasSettlementRecords) {
                        foreach ($existingSettlements as $settlement) {
                            if ($settlement->transaction && $settlement->transaction->visibility !== $visibility) {
                                $settlement->transaction->update(['visibility' => $visibility]);
                            }
                        }

                        if ($minorAmount > $existingSettledMinor) {
                            if ($requestedStatus === 'settled') {
                                $deltaMinor = $minorAmount - $existingSettledMinor;
                                $deltaDate = now();

                                $deltaTx = Transaction::create([
                                    'family_id' => $familyId,
                                    'user_id' => $user->id,
                                    'category_id' => $categoryId,
                                    'type' => $type === 'lent' ? 'income' : 'expense',
                                    'amount' => $deltaMinor,
                                    'date' => $deltaDate->toDateString(),
                                    'note' => $settleNote,
                                    'visibility' => $visibility,
                                ]);

                                DebtSettlement::create([
                                    'debt_id' => $debt->id,
                                    'transaction_id' => $deltaTx->id,
                                    'user_id' => $user->id,
                                    'amount' => $deltaMinor,
                                    'date' => $deltaDate->toDateString(),
                                    'note' => $settleNote,
                                ]);

                                $settlementTxId = $deltaTx->id;
                                $settledAt = $deltaDate;
                                $settledAmount = $minorAmount;
                            } else {
                                $status = 'partially_settled';
                                $settlementTxId = $debt->settlement_transaction_id;
                                $settledAt = null;
                                $settledAmount = $existingSettledMinor;
                            }
                        } else {
                            $settlementTxId = $debt->settlement_transaction_id;
                            $settledAt = $debt->settled_at ?? now();
                            $settledAmount = $existingSettledMinor;
                        }
                    } else {
                        $settledDate = $debt->settled_at ? $this->parseDate($debt->settled_at)->toDateString() : now()->toDateString();

                        $settlementTx = Transaction::updateOrCreate(
                            ['id' => $debt->settlement_transaction_id],
                            [
                                'family_id' => $familyId,
                                'user_id' => $debt->user_id ?? $user->id,
                                'category_id' => $categoryId,
                                'type' => $type === 'lent' ? 'income' : 'expense',
                                'amount' => $minorAmount,
                                'date' => $settledDate,
                                'note' => $settleNote,
                                'visibility' => $visibility,
                            ]
                        );

                        $settlementTxId = $settlementTx->id;
                        $settledAt = $debt->settled_at ?? now();
                        $settledAmount = $minorAmount;
                    }
                }

                // 3. Save Debt
                $debt->fill([
                    'person_name' => $personName,
                    'type' => $type,
                    'amount' => $minorAmount,
                    'settled_amount' => $settledAmount,
                    'date' => $date,
                    'due_date' => $dueDate,
                    'note' => $note,
                    'visibility' => $visibility,
                    'status' => $status,
                    'settled_at' => $settledAt,
                    'transaction_id' => $initialTx->id,
                    'settlement_transaction_id' => $settlementTxId,
                ])->save();

                $message = $type === 'lent'
                    ? ($isNew ? __('Lent record added successfully.') : __('Lent record updated successfully.'))
                    : ($isNew ? __('Borrowed record added successfully.') : __('Borrowed record updated successfully.'));
                $statusCode = $isNew ? 201 : 200;

                if ($visibility === 'shared') {
                    $this->notifyFamilyDebt($familyId, $user->id, "{$user->name} recorded {$type}: {$personName}");
                }

                return $this->successResponse(
                    $this->formatDebt($debt->fresh(['user', 'transaction', 'settlementTransaction'])),
                    $message,
                    $statusCode
                );
            });

            if ($response->getStatusCode() < 400) {
                FamilyCache::bump($familyId);
            }

            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e, 'Save debt failed');
        }
    }

    /**
     * Display the specified debt record.
     */
    public function show(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $debt = Debt::where('family_id', $familyId)
                ->visibleTo($user)
                ->with(['user', 'transaction', 'settlementTransaction'])
                ->find($id);

            if (! $debt) {
                return $this->errorResponse(__('Debt record not found.'), 404);
            }

            return $this->successResponse($this->formatDebt($debt), __('Debt record retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Show debt failed');
        }
    }

    /**
     * Settle a debt record (mark as settled and generate reverse transaction).
     */
    public function settle(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $validator = Validator::make($request->all(), [
                'amount' => 'nullable|numeric|min:0.01',
                'date' => 'nullable|date',
                'note' => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation error.'), 422, $validator->errors());
            }

            $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
            $currencyService = app(CurrencyService::class);

            if ($request->filled('amount') && ! $currencyService->hasValidPrecision($request->input('amount'), $currency)) {
                $decimals = $currencyService->getCurrencyModel($currency)?->decimal_places ?? 2;

                return $this->errorResponse(__('Validation failed.'), 422, [
                    'amount' => [$decimals === 0
                        ? __('The :attribute must be a whole number for :currency.', ['attribute' => 'amount', 'currency' => $currency])
                        : __('The :attribute may not have more than :decimals decimal places for :currency.', ['attribute' => 'amount', 'decimals' => $decimals, 'currency' => $currency])],
                ]);
            }
            $settleDate = $request->filled('date')
                ? $this->parseDate($request->input('date'))
                : now();

            $response = DB::transaction(function () use ($id, $familyId, $user, $request, $currency, $currencyService, $settleDate) {
                $debt = Debt::where('family_id', $familyId)->lockForUpdate()->find($id);

                if (! $debt) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                if ($debt->visibility === 'personal' && $debt->user_id !== $user->id) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                if ($debt->status === 'settled') {
                    return $this->successResponse(
                        $this->formatDebt($debt->load(['user', 'transaction', 'settlementTransaction', 'settlements.transaction'])),
                        __('Debt record is already settled.')
                    );
                }

                // Minor-unit integer math for financial precision under lock
                $totalMinor = (int) $debt->amount;
                $settledMinor = (int) $debt->settled_amount;
                $remainingMinor = max(0, $totalMinor - $settledMinor);

                if ($remainingMinor <= 0) {
                    return $this->errorResponse(__('This debt is already settled.'), 422);
                }

                if ($request->filled('amount')) {
                    $settleMinor = $currencyService->toMinorUnits($request->input('amount'), $currency);

                    if ($settleMinor > $remainingMinor) {
                        $remainingFormatted = $currencyService->formatMajorAmount($remainingMinor, $currency);

                        return $this->errorResponse(__('Settlement amount cannot exceed remaining balance of :amount.', ['amount' => $remainingFormatted]), 422);
                    }
                } else {
                    $settleMinor = $remainingMinor;
                }

                $categoryId = $debt->transaction?->category_id ?? Category::where('slug', 'others')->value('id');
                $settleTxType = $debt->type === 'lent' ? 'income' : 'expense';
                $settleAction = $debt->type === 'lent' ? 'Received from' : 'Paid to';

                if ($request->filled('note')) {
                    $settleTxNote = $request->input('note');
                } else {
                    $settleTxNote = "Settled: {$settleAction} {$debt->person_name}";
                    if (! empty($debt->note)) {
                        $settleTxNote .= ": {$debt->note}";
                    }
                }

                $settlementTx = Transaction::create([
                    'family_id' => $familyId,
                    'user_id' => $user->id,
                    'category_id' => $categoryId,
                    'type' => $settleTxType,
                    'amount' => $settleMinor,
                    'date' => $settleDate->toDateString(),
                    'note' => $settleTxNote,
                    'visibility' => $debt->visibility,
                ]);

                DebtSettlement::create([
                    'debt_id' => $debt->id,
                    'transaction_id' => $settlementTx->id,
                    'user_id' => $user->id,
                    'amount' => $settleMinor,
                    'date' => $settleDate->toDateString(),
                    'note' => $settleTxNote,
                ]);

                $newSettledMinor = $settledMinor + $settleMinor;
                $isFull = ($newSettledMinor >= $totalMinor);

                $debt->update([
                    'settled_amount' => $newSettledMinor,
                    'status' => $isFull ? 'settled' : 'partially_settled',
                    'settled_at' => $isFull ? $settleDate : null,
                    'settlement_transaction_id' => $settlementTx->id,
                ]);

                $message = $isFull ? __('Debt settled successfully.') : __('Partial debt settlement recorded successfully.');

                if ($debt->visibility === 'shared') {
                    $this->notifyFamilyDebt($familyId, $user->id, "{$user->name} settled debt with {$debt->person_name}");
                }

                return $this->successResponse(
                    $this->formatDebt($debt->fresh(['user', 'transaction', 'settlementTransaction', 'settlements.transaction'])),
                    $message
                );
            });

            if ($response->getStatusCode() < 400) {
                FamilyCache::bump($familyId);
            }

            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e, 'Settle debt failed');
        }
    }

    /**
     * Soft-delete the specified debt record and its linked transactions.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $response = DB::transaction(function () use ($id, $familyId, $user) {
                $debt = Debt::where('family_id', $familyId)->lockForUpdate()->find($id);

                if (! $debt) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                // Personal debts can only be deleted by their creator
                if ($debt->visibility === 'personal' && $debt->user_id !== $user->id) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                if ($debt->transaction) {
                    $debt->transaction->delete();
                }

                if ($debt->settlementTransaction) {
                    $debt->settlementTransaction->delete();
                }

                foreach ($debt->settlements as $settlement) {
                    $settlement->transaction?->delete();
                    $settlement->delete();
                }

                $debt->delete();

                return $this->successResponse(null, $debt->type === 'lent' ? __('Lent record deleted successfully.') : __('Borrowed record deleted successfully.'));
            });

            if ($response->getStatusCode() < 400) {
                FamilyCache::bump($familyId);
            }

            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e, 'Delete debt failed');
        }
    }

    /**
     * Restore the specified soft-deleted debt record and its linked transactions.
     */
    public function restore(Request $request, int|string $id): JsonResponse
    {
        try {
            $familyId = tenant('id');

            if (! $familyId) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();

            $response = DB::transaction(function () use ($id, $familyId, $user) {
                $debt = Debt::onlyTrashed()->where('family_id', $familyId)->lockForUpdate()->find($id);

                if (! $debt) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                if ($debt->visibility === 'personal' && $debt->user_id !== $user->id) {
                    return $this->errorResponse(__('Debt record not found.'), 404);
                }

                $debt->restore();
                $debt->transaction()->withTrashed()->restore();
                $debt->settlementTransaction()->withTrashed()->restore();

                foreach (DebtSettlement::onlyTrashed()->where('debt_id', $debt->id)->get() as $settlement) {
                    $settlement->transaction()->withTrashed()->restore();
                    $settlement->restore();
                }

                return $this->successResponse(null, __('Debt restored successfully.'));
            });

            if ($response->getStatusCode() < 400) {
                FamilyCache::bump($familyId);
            }

            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e, 'Restore debt failed');
        }
    }

    /**
     * Format a debt model and its linked transactions with currency display metadata.
     *
     * @return array<string, mixed>
     */
    protected function formatDebt(Debt $debt): array
    {
        $currency = strtoupper((string) (tenant('currency') ?: 'USD'));
        $currencyService = app(CurrencyService::class);

        $data = $debt->toArray();
        $amountMinor = (int) $debt->amount;
        $settledMinor = (int) $debt->settled_amount;
        $remainingMinor = (int) $debt->remaining_amount;

        $data['amount'] = $currencyService->formatMajorAmount($amountMinor, $currency);
        $data['currency'] = $currency;
        $data['settled_amount'] = $currencyService->toMajorUnits($settledMinor, $currency);
        $data['remaining_amount'] = $currencyService->toMajorUnits($remainingMinor, $currency);

        $data['display'] = $currencyService->formatMinorUnits($amountMinor, $currency);
        $data['display']['settled'] = $currencyService->formatMinorUnits($settledMinor, $currency);
        $data['display']['remaining'] = $currencyService->formatMinorUnits($remainingMinor, $currency);

        if ($debt->relationLoaded('transaction') && $debt->transaction) {
            $txMinor = (int) $debt->transaction->amount;
            $data['transaction']['amount'] = $currencyService->formatMajorAmount($txMinor, $currency);
            $data['transaction']['currency'] = $currency;
            $data['transaction']['display'] = $currencyService->formatMinorUnits($txMinor, $currency);
        }

        if ($debt->relationLoaded('settlementTransaction') && $debt->settlementTransaction) {
            $stxMinor = (int) $debt->settlementTransaction->amount;
            $data['settlement_transaction']['amount'] = $currencyService->formatMajorAmount($stxMinor, $currency);
            $data['settlement_transaction']['currency'] = $currency;
            $data['settlement_transaction']['display'] = $currencyService->formatMinorUnits($stxMinor, $currency);
        }

        if ($debt->relationLoaded('settlements') && $debt->settlements) {
            $data['settlements'] = $debt->settlements->map(function ($settlement) use ($currencyService, $currency) {
                $sData = $settlement->toArray();
                $sMinor = (int) $settlement->amount;
                $sData['amount'] = $currencyService->formatMajorAmount($sMinor, $currency);
                $sData['currency'] = $currency;
                $sData['display'] = $currencyService->formatMinorUnits($sMinor, $currency);
                if ($settlement->relationLoaded('transaction') && $settlement->transaction) {
                    $stMinor = (int) $settlement->transaction->amount;
                    $sData['transaction']['amount'] = $currencyService->formatMajorAmount($stMinor, $currency);
                    $sData['transaction']['currency'] = $currency;
                    $sData['transaction']['display'] = $currencyService->formatMinorUnits($stMinor, $currency);
                }

                return $sData;
            })->toArray();
        }

        return $data;
    }

    /**
     * Notify other family members about a shared debt creation, update, or settlement.
     */
    protected function notifyFamilyDebt(string $familyId, int $actorId, string $body): void
    {
        $family = Family::find($familyId);

        if (! $family) {
            return;
        }

        $recipientIds = $family->users()
            ->where('users.id', '!=', $actorId)
            ->pluck('users.id')
            ->all();

        SendFcmNotificationJob::sendToUsers(
            $recipientIds,
            $family->name,
            $body,
            [
                'type' => 'credit_debit',
                'screen' => 'CreditDebit',
            ]
        );
    }
}
