<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $identifier = strtolower(trim((string) $request->input('usuario')));
            $key = $identifier.'|'.$request->ip();

            return [
                Limit::perMinute(5)->by($key),
                Limit::perHour(30)->by($key),
            ];
        });

        RateLimiter::for('api', function (Request $request) {
            $token = (string) $request->bearerToken();

            if ($token !== '') {
                return Limit::perMinute(300)
                    ->by('api-token:'.hash('sha256', $token));
            }

            return Limit::perMinute(120)->by('api-ip:'.$request->ip());
        });

        RateLimiter::for('expensive', function (Request $request) {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(2)->by('expensive-minute:'.$actor),
                Limit::perHour(10)->by('expensive-hour:'.$actor),
            ];
        });

        RateLimiter::for('uploads', function (Request $request) {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(10)->by('uploads-minute:'.$actor),
                Limit::perHour(100)->by('uploads-hour:'.$actor),
            ];
        });

        RateLimiter::for('sunat', function (Request $request) {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(10)->by('sunat:'.$actor);
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
