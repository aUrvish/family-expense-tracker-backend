<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class IdentifyFamily
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $familyId = $token instanceof PersonalAccessToken
            ? $token->family_id
            : $user?->families()->value('families.id');

        if (! $familyId || ! Str::isUuid($familyId)) {
            abort(400, __('Family ID is required.'));
        }

        $family = $user?->families()->where('families.id', $familyId)->first();

        if (! $family) {
            abort(403, __('You are not a member of this family.'));
        }

        tenancy()->initialize($family);

        return $next($request);
    }
}
