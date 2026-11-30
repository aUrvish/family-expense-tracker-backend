<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class SettingsController extends Controller
{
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
            ], 'Currencies retrieved successfully.');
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
                $input['language'] = trim($input['language']);
            }

            $validator = Validator::make($input, [
                'currency' => [
                    'required_without:language',
                    'string',
                    'max:3',
                    Rule::exists('currencies', 'code')->where('is_active', true),
                ],
                'language' => ['required_without:currency', 'string', 'min:2', 'max:10'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed.', 422, $validator->errors());
            }

            $validated = $validator->validated();
            $user = $request->user();
            $family = tenant();

            if (array_key_exists('currency', $validated) && ! $user->isOwner()) {
                return $this->errorResponse('Only family owners can change the family currency.', 403);
            }

            if (array_key_exists('currency', $validated)) {
                $family->update(['currency' => $validated['currency']]);
            }

            if (array_key_exists('language', $validated)) {
                $user->update(['language' => $validated['language']]);
            }

            return $this->successResponse([
                'currency' => $family->effectiveCurrency(),
                'language' => $user->language ?? 'en',
            ], 'Settings updated successfully.');
        } catch (Throwable $e) {
            return $this->handleException($e, 'Update settings failed');
        }
    }
}
