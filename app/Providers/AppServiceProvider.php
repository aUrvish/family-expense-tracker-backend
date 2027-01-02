<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        RateLimiter::for('auth-login', function (Request $request) {
            $email = (string) $request->input('email');

            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perMinute(5)->by($email ? strtolower(trim($email)).'|'.$request->ip() : $request->ip()),
            ];
        });

        RateLimiter::for('auth-register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('auth-forgot-password', function (Request $request) {
            $email = (string) $request->input('email');

            return [
                Limit::perMinutes(15, 3)->by($request->ip()),
                Limit::perMinutes(15, 3)->by($email ? strtolower(trim($email)).'|'.$request->ip() : $request->ip()),
            ];
        });

        RateLimiter::for('auth-reset-password', function (Request $request) {
            $email = (string) $request->input('email');

            return [
                Limit::perMinutes(15, 5)->by($request->ip()),
                Limit::perMinutes(15, 5)->by($email ? strtolower(trim($email)).'|'.$request->ip() : $request->ip()),
            ];
        });
    }
}
