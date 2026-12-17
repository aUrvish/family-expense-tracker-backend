<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Currency;
use App\Models\Debt;
use App\Models\DebtSettlement;
use App\Models\Family;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Services\FamilyCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class SettingsController extends Controller
{
    /**
     * List all supported application locales.
     */
    public function locales(): JsonResponse
    {
        try {
            return $this->successResponse([
                'locales' => array_values(config('locales.supported', [])),
            ], __('Locales retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch locales failed');
        }
    }

    /**
     * List all active currencies available for selection in settings.
     */
    public function currencies(): JsonResponse
    {
        try {
            $currencies = Cache::remember('currencies:active', now()->addHours(24), function () {
                return Currency::active()
                    ->orderBy('name')
                    ->get(['code', 'name', 'symbol', 'decimal_places'])
                    ->toArray();
            });

            return $this->successResponse([
                'currencies' => $currencies,
            ], __('Currencies retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch currencies failed');
        }
    }

    /**
     * Update family currency (owner only) and/or per-user preferred language.
     */
    public function update(Request $request): JsonResponse
    {
        try {
            // 1. Normalize and validate input
            $input = $request->all();

            if (isset($input['currency']) && is_string($input['currency'])) {
                $input['currency'] = strtoupper(trim($input['currency']));
            }

            if (isset($input['language']) && is_string($input['language'])) {
                $input['language'] = strtolower(trim($input['language']));
            }

            $supportedLocales = array_keys(config('locales.supported', []));

            $validator = Validator::make($input, [
                'currency' => [
                    'required_without_all:language,family_spend_alerts,budget_alerts',
                    'string',
                    'max:3',
                    Rule::exists('currencies', 'code')->where('is_active', true),
                ],
                'language' => [
                    'required_without_all:currency,family_spend_alerts,budget_alerts',
                    'string',
                    Rule::in($supportedLocales),
                ],
                'family_spend_alerts' => ['sometimes', 'boolean'],
                'budget_alerts' => ['sometimes', 'boolean'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $validated = $validator->validated();
            $user = $request->user();
            $family = tenant();

            // 2. Owner-only currency update (locked; allowed only before any financial records exist)
            if (array_key_exists('currency', $validated)) {
                if (! $user->isOwner()) {
                    return $this->errorResponse(__('Only family owners can change the family currency.'), 403);
                }

                if ($validated['currency'] !== $family->effectiveCurrency()) {
                    $error = DB::transaction(function () use ($family, $validated): ?JsonResponse {
                        $lockedFamily = Family::where('id', $family->id)->lockForUpdate()->firstOrFail();

                        $hasFinancialRecords = Transaction::withTrashed()->where('family_id', $lockedFamily->id)->exists()
                            || Budget::where('family_id', $lockedFamily->id)->exists()
                            || Debt::withTrashed()->where('family_id', $lockedFamily->id)->exists()
                            || DebtSettlement::withTrashed()
                                ->whereHas('debt', fn ($q) => $q->withTrashed()->where('family_id', $lockedFamily->id))
                                ->exists()
                            || RecurringTransaction::withTrashed()->where('family_id', $lockedFamily->id)->exists();

                        if ($hasFinancialRecords) {
                            $message = __('Family currency cannot be changed after financial records exist.');

                            return $this->errorResponse($message, 422, ['currency' => [$message]]);
                        }

                        $lockedFamily->update(['currency' => $validated['currency']]);

                        return null;
                    });

                    if ($error) {
                        return $error;
                    }

                    $family->refresh();
                    FamilyCache::bump($family->id);
                }
            }

            // 3. Per-user language and notification preferences
            $userUpdates = [];

            if (array_key_exists('language', $validated)) {
                $userUpdates['language'] = $validated['language'];
                App::setLocale($validated['language']);
            }

            if (array_key_exists('family_spend_alerts', $validated)) {
                $userUpdates['family_spend_alerts'] = (bool) $validated['family_spend_alerts'];
            }

            if (array_key_exists('budget_alerts', $validated)) {
                $userUpdates['budget_alerts'] = (bool) $validated['budget_alerts'];
            }

            if ($userUpdates !== []) {
                $user->update($userUpdates);
            }

            return $this->successResponse([
                'currency' => $family->effectiveCurrency(),
                'language' => $user->language ?? 'en',
                'family_spend_alerts' => (bool) ($user->family_spend_alerts ?? true),
                'budget_alerts' => (bool) ($user->budget_alerts ?? true),
            ], __('Settings updated successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Update settings failed');
        }
    }
}
