<?php

namespace App\Http\Controllers;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\PersonalAccessToken;
use App\Services\FamilyCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class FamilyController extends Controller
{
    /**
     * List all families the authenticated user belongs to along with their role and member count.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $families = $request->user()
                ->families()
                ->withCount('users')
                ->get();

            return $this->successResponse([
                'families' => $families,
            ], __('Families retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch families failed');
        }
    }

    /**
     * Create a new family (with `name`), update an existing family (with `id` and `name`),
     * or join an existing family (with `invite_code`).
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $input = $request->all();

            if (isset($input['currency']) && is_string($input['currency'])) {
                $input['currency'] = strtoupper(trim($input['currency']));
            }

            $validator = Validator::make($input, [
                'id' => ['nullable', 'uuid', 'exists:families,id'],
                'name' => ['required_without:invite_code', 'nullable', 'string', 'max:255', 'prohibits:invite_code'],
                'invite_code' => ['required_without:name', 'nullable', 'string', 'max:64', 'prohibits:name,id,currency'],
                'currency' => [
                    'nullable',
                    'string',
                    'max:3',
                    'prohibits:invite_code',
                    Rule::exists('currencies', 'code')->where('is_active', true),
                ],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $data = $validator->validated();
            $user = $request->user();

            if (! empty($data['id'])) {
                $family = $user->families()->where('families.id', $data['id'])->first();

                if (! $family) {
                    return $this->errorResponse(__('Family not found.'), 404);
                }

                if ($family->pivot?->role !== 'owner') {
                    return $this->errorResponse(__('Only family owners can update the family.'), 403);
                }

                $family->update([
                    'name' => trim($data['name']),
                ]);

                FamilyCache::bump($family->id);

                return $this->successResponse([
                    'family' => [
                        'id' => $family->id,
                        'name' => $family->name,
                        'currency' => $family->effectiveCurrency(),
                        'role' => 'owner',
                    ],
                ], __('Family updated successfully.'));
            }

            if (! empty($data['invite_code'])) {
                $family = DB::transaction(function () use ($data, $user) {
                    $invitation = FamilyInvitation::where('code', trim($data['invite_code']))
                        ->lockForUpdate()
                        ->first();

                    if (! $invitation || ! $invitation->isValid()) {
                        throw ValidationException::withMessages([
                            'invite_code' => [__('The provided invitation code is invalid or expired.')],
                        ]);
                    }

                    $family = Family::findOrFail($invitation->family_id);

                    if ($family->users()->where('users.id', $user->id)->exists()) {
                        throw ValidationException::withMessages([
                            'invite_code' => [__('You are already a member of this family.')],
                        ]);
                    }

                    $family->users()->attach($user->id, ['role' => 'member']);

                    return $family;
                });

                FamilyCache::bump($family->id);

                $token = $user->currentAccessToken();
                if ($token instanceof PersonalAccessToken) {
                    $token->forceFill(['family_id' => $family->id])->save();
                }

                $ownerIds = $family->users()
                    ->wherePivot('role', 'owner')
                    ->where('users.id', '!=', $user->id)
                    ->pluck('users.id')
                    ->all();

                SendFcmNotificationJob::sendToUsers(
                    $ownerIds,
                    $family->name,
                    "{$user->name} joined {$family->name}",
                    [
                        'type' => 'family_invite',
                        'screen' => 'Family',
                    ]
                );

                return $this->successResponse([
                    'family' => [
                        'id' => $family->id,
                        'name' => $family->name,
                        'currency' => $family->effectiveCurrency(),
                        'role' => 'member',
                    ],
                ], __('Joined family successfully.'));
            }

            $family = DB::transaction(function () use ($data, $user) {
                $family = Family::create([
                    'name' => trim($data['name']),
                    'currency' => $data['currency'] ?? 'USD',
                ]);

                $family->users()->attach($user->id, ['role' => 'owner']);

                return $family;
            });

            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->forceFill(['family_id' => $family->id])->save();
            }

            return $this->successResponse([
                'family' => [
                    'id' => $family->id,
                    'name' => $family->name,
                    'currency' => $family->effectiveCurrency(),
                    'role' => 'owner',
                ],
            ], __('Family created successfully.'), 201);
        } catch (Throwable $e) {
            return $this->handleException($e, 'Save family membership failed');
        }
    }

    /**
     * Display a listing of family members in the active household.
     */
    public function members(): JsonResponse
    {
        try {
            $family = tenant();

            if (! $family) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $members = Cache::remember(
                FamilyCache::key($family->id, 'members'),
                now()->addHour(),
                function () use ($family) {
                    return $family->users()
                        ->orderBy('name')
                        ->get()
                        ->map(function ($member) {
                            return [
                                'id' => $member->id,
                                'name' => $member->name,
                                'email' => $member->email,
                                'role' => $member->pivot?->role ?? 'member',
                                'joined_at' => $member->pivot?->created_at?->timestamp ?? $member->created_at,
                            ];
                        })
                        ->all();
                }
            );

            return $this->successResponse($members, __('Family members retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch family members failed');
        }
    }

    /**
     * Display the profile of a specific family member.
     */
    public function show(int|string $id): JsonResponse
    {
        try {
            $family = tenant();

            if (! $family) {
                return $this->errorResponse(__('Family context is required.'), 400);
            }

            $member = $family->users()->where('users.id', $id)->first();

            if (! $member) {
                return $this->errorResponse(__('Family member not found.'), 404);
            }

            $data = [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->pivot?->role ?? 'member',
                'joined_at' => $member->pivot?->created_at?->timestamp ?? $member->created_at,
            ];

            return $this->successResponse($data, __('Family member profile retrieved successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Fetch family member profile failed');
        }
    }

    /**
     * Switch the active family bound to the current access token.
     */
    public function switch(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'family_id' => ['required', 'uuid', 'exists:families,id'],
            ]);

            if ($validator->fails()) {
                return $this->errorResponse(__('Validation failed.'), 422, $validator->errors());
            }

            $user = $request->user();
            $family = $user->families()
                ->where('families.id', $validator->validated()['family_id'])
                ->first();

            if (! $family) {
                return $this->errorResponse(__('You do not belong to the selected family.'), 403);
            }

            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->forceFill(['family_id' => $family->id])->save();
            }

            return $this->successResponse([
                'family' => [
                    'id' => $family->id,
                    'name' => $family->name,
                    'currency' => $family->effectiveCurrency(),
                    'role' => $family->pivot?->role ?? 'member',
                ],
            ], __('Switched family successfully.'));
        } catch (Throwable $e) {
            return $this->handleException($e, 'Switch family failed');
        }
    }
}
