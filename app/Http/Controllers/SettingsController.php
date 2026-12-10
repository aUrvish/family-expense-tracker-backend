<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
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
            $currencies = Currency::active()
                ->orderBy('name')
                ->get(['code', 'name', 'symbol', 'decimal_places']);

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
                    'required_without:language',
                    'string',
                    'max:3',
                    Rule::exists('currencies', 'code')->where('is_active', true),
                ],
                'language' => ['required_without:currency', 'string', Rule::in($supportedLocales)],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $validated = $validator->validated();
            $user = $request->user();
            $family = tenant();

            if (array_key_exists('currency', $validated) && ! $user->isOwner()) {
                return $this->errorResponse(__('Only family owners can change the family currency.'), 403);
            }

            if (array_key_exists('currency', $validated)) {
                $family->update(['currency' => $validated['currency']]);
            }

            if (array_key_exists('language', $validated)) {
                $user->update(['language' => $validated['language']]);
                App::setLocale($validated['language']);
            }

            return $this->successResponse([
                'currency' => $family->effectiveCurrency(),
                'language' => $user->language ?? 'en',
            ], __('Settings updated successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Update settings failed');
        }
    }
}
