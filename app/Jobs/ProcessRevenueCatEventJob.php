<?php

namespace App\Jobs;

use App\Models\Family;
use App\Models\RecurringTransaction;
use App\Services\FamilyCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessRevenueCatEventJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $event
     */
    public function __construct(public array $event) {}

    /**
     * Process the RevenueCat webhook event and update the owner's families.
     */
    public function handle(): void
    {
        // 1. Skip sandbox (unless enabled) and TEST events
        $environment = strtoupper((string) ($this->event['environment'] ?? ''));

        if ($environment === 'SANDBOX' && ! config('revenuecat.accept_sandbox')) {
            return;
        }

        $eventType = (string) ($this->event['type'] ?? '');
        $rcEventId = (string) ($this->event['id'] ?? '');

        if ($eventType === 'TEST' || $eventType === '') {
            return;
        }

        // 2. Map event type to target plan (null = keep current plan, false = ignore event)
        $entitlements = array_map('strtolower', (array) ($this->event['entitlement_ids'] ?? []));
        $productId = strtolower((string) ($this->event['product_id'] ?? ''));
        $paidPlan = (in_array('max', $entitlements, true) || str_contains($productId, 'max')) ? 'max' : 'pro';

        $targetPlan = match ($eventType) {
            'INITIAL_PURCHASE', 'RENEWAL', 'UNCANCELLATION', 'PRODUCT_CHANGE' => $paidPlan,
            'CANCELLATION', 'BILLING_ISSUE' => null,
            'EXPIRATION' => 'free',
            default => false,
        };

        if ($targetPlan === false) {
            Log::info('RevenueCat webhook event ignored', ['rc_event_id' => $rcEventId, 'event_type' => $eventType]);

            return;
        }

        // 3. Find all families owned by app_user_id (= users.id)
        $appUserId = (string) ($this->event['app_user_id'] ?? '');
        $ownedFamilyIds = ctype_digit($appUserId)
            ? Family::whereHas('users', fn ($q) => $q->where('users.id', (int) $appUserId)->where('family_user.role', 'owner'))
                ->pluck('id')
                ->all()
            : [];

        if ($ownedFamilyIds === []) {
            Log::info('RevenueCat webhook owner or owned family not found', ['rc_event_id' => $rcEventId, 'app_user_id' => $appUserId]);

            return;
        }

        // 4. Apply plan update atomically, skipping out-of-order events
        $eventTimestampMs = isset($this->event['event_timestamp_ms']) ? (int) $this->event['event_timestamp_ms'] : null;

        DB::transaction(function () use ($ownedFamilyIds, $targetPlan, $eventTimestampMs): void {
            foreach ($ownedFamilyIds as $familyId) {
                $family = Family::where('id', $familyId)->lockForUpdate()->first();

                if (! $family) {
                    continue;
                }

                $lastEventKey = "rc_last_event_at:{$family->id}";
                $lastEventAt = Cache::get($lastEventKey);

                if ($lastEventAt !== null && $eventTimestampMs !== null && $eventTimestampMs < (int) $lastEventAt) {
                    continue;
                }

                if ($targetPlan !== null) {
                    $family->update(['plan' => $targetPlan]);

                    if ($targetPlan === 'free') {
                        $recurringLimit = $family->planLimit('recurring_limit');

                        if ($recurringLimit !== null) {
                            $keepIds = RecurringTransaction::where('family_id', $family->id)
                                ->where('status', 'active')
                                ->orderBy('created_at')
                                ->orderBy('id')
                                ->limit($recurringLimit)
                                ->pluck('id');

                            RecurringTransaction::where('family_id', $family->id)
                                ->where('status', 'active')
                                ->whereNotIn('id', $keepIds)
                                ->update(['status' => 'paused']);
                        }
                    }

                    FamilyCache::bump($family->id);
                }

                if ($eventTimestampMs !== null) {
                    Cache::put($lastEventKey, $eventTimestampMs, now()->addDays(30));
                }
            }
        });
    }
}
