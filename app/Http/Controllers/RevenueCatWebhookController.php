<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessRevenueCatEventJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Throwable;

class RevenueCatWebhookController extends Controller
{
    /**
     * Receive and queue a RevenueCat webhook event after verifying authorization.
     */
    public function handle(Request $request): JsonResponse
    {
        try {
            $expectedAuth = (string) config('revenuecat.webhook_auth', '');
            $providedAuth = (string) $request->header('Authorization', '');

            if ($expectedAuth === '' || ! hash_equals($expectedAuth, $providedAuth)) {
                return $this->errorResponse(__('Unauthorized.'), 401);
            }

            $validator = Validator::make($request->all(), [
                'event' => ['required', 'array'],
                'event.id' => ['required', 'string', 'max:255'],
                'event.type' => ['required', 'string', 'max:64'],
                'event.app_user_id' => ['nullable', 'string', 'max:255'],
                'event.environment' => ['nullable', 'string', 'max:32'],
                'event.event_timestamp_ms' => ['nullable', 'integer'],
                'event.expiration_at_ms' => ['nullable', 'integer'],
                'event.product_id' => ['nullable', 'string', 'max:255'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $event = $request->input('event');
            $eventType = (string) $event['type'];

            if ($eventType === 'TEST') {
                return $this->successResponse(['received' => true], __('Test webhook received.'));
            }

            $rcEventId = (string) $event['id'];

            if (! Cache::add("rc_event:{$rcEventId}", true, now()->addDays(7))) {
                return $this->successResponse(['duplicate' => true], __('Event already processed.'));
            }

            ProcessRevenueCatEventJob::dispatch($event);

            return $this->successResponse(['queued' => true], __('Webhook received.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Process RevenueCat webhook failed');
        }
    }
}
