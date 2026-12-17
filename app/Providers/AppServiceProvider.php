<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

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
        // API_RATE_LIMIT requêtes/min (60 par défaut) par utilisateur authentifié, sinon par IP
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(config()->integer('api.rate_limit'))
            ->by($request->user()?->id ?: $request->ip()));

        // Anti-force brute : 5 tentatives/min par couple e-mail + IP
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip()));
    }
}
