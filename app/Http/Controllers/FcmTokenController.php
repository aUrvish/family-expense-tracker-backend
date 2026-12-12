<?php

namespace App\Http\Controllers;

use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class FcmTokenController extends Controller
{
    /**
     * Register or reassign an FCM device token for the authenticated user.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'token' => ['required', 'string', 'max:500'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $data = $validator->validated();
            $user = $request->user();

            $deviceToken = DeviceToken::updateOrCreate(
                ['token' => $data['token']],
                ['user_id' => $user->id]
            );

            return $this->successResponse([
                'device_token' => $deviceToken,
            ], __('FCM token saved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Save FCM token failed');
        }
    }

    /**
     * Remove a specific FCM token (or all tokens for the user if token is omitted).
     */
    public function destroy(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'token' => ['nullable', 'string', 'max:500'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $user = $request->user();
            $token = $request->input('token');

            $query = DeviceToken::where('user_id', $user->id);

            if (is_string($token) && $token !== '') {
                $query->where('token', $token);
            }

            $query->delete();

            return $this->successResponse(null, __('FCM token deleted successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Delete FCM token failed');
        }
    }
}
