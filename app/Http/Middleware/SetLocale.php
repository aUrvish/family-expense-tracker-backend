<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Resolve and apply the request locale from Accept-Language header or authenticated user preference.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $supported = array_keys(config('locales.supported', []));
        $locale = null;

        $user = $request->user() ?? auth('sanctum')->user();
        $userLanguage = $user?->language;

        if (is_string($userLanguage) && in_array($userLanguage, $supported, true)) {
            $locale = $userLanguage;
        }

        if (! $locale) {
            $locale = $this->resolveFromHeader($request->header('Accept-Language'), $supported);
        }

        $locale = $locale ?: (string) config('locales.default', 'en');

        App::setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }

    /**
     * Match an Accept-Language header value (e.g. "hi-IN,hi;q=0.9,en;q=0.8") against supported locales.
     *
     * @param  array<int, string>  $supported
     */
    private function resolveFromHeader(?string $header, array $supported): ?string
    {
        if (! $header) {
            return null;
        }

        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));

            if ($tag === '') {
                continue;
            }

            if (in_array($tag, $supported, true)) {
                return $tag;
            }

            $primary = explode('-', str_replace('_', '-', $tag))[0];

            if (in_array($primary, $supported, true)) {
                return $primary;
            }
        }

        return null;
    }
}
