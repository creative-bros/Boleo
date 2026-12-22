<?php

namespace App\Providers;

use Carbon\Carbon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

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
        Carbon::useMonthsOverflow(false);

        $accountKey = static fn (Request $request): string => hash('sha256', mb_strtolower(trim(
            is_string($request->input('email')) ? $request->input('email') : ''
        )));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(20)->by('login-ip:'.$request->ip()),
            Limit::perMinute(5)->by('login-account:'.$accountKey($request)),
        ]);
        RateLimiter::for('recovery', fn (Request $request) => [
            Limit::perMinute(5)->by('recovery-ip:'.$request->ip()),
            Limit::perHour(5)->by('recovery-account:'.$accountKey($request)),
        ]);

        $residentAccountKey = static fn (Request $request): string => hash('sha256', mb_strtolower(trim(
            $request->input('condominium_profile_id').'|'.$request->input('unit_number')
        )));

        RateLimiter::for('resident-login', fn (Request $request) => [
            Limit::perMinute(20)->by('resident-login-ip:'.$request->ip()),
            Limit::perMinute(5)->by('resident-login-account:'.$residentAccountKey($request)),
        ]);

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }
    }
}
