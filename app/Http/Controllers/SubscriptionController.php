<?php

namespace App\Http\Controllers;

use App\Models\RecurringTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class SubscriptionController extends Controller
{
    /**
     * Return the active family's subscription plan and usage against plan limits.
     */
    public function status(Request $request): JsonResponse
    {
        try {
            $family = tenant();

            if (! $family) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $user = $request->user();
            $plan = $family->plan ?: 'free';

            return $this->successResponse([
                'plan' => $plan,
                'member_limit' => $family->planLimit('member_limit'),
                'members_used' => $family->users()->count(),
                'recurring_limit' => $family->planLimit('recurring_limit'),
                'recurring_used' => RecurringTransaction::where('family_id', $family->id)
                    ->where('status', 'active')
                    ->count(),
                'owned_families_limit' => $family->planLimit('owned_families_limit'),
                'owned_families_used' => $user->families()->wherePivot('role', 'owner')->count(),
                'history_days' => $family->planLimit('history_days'),
                'is_owner' => $user->isOwner(),
            ], __('Subscription status retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch subscription status failed');
        }
    }
}
