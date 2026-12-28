<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const HOME = '/home';

    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/api.php'));
        });
    }

    protected function configureRateLimiting()
    {
        // 🔹 DEFAULT API: dipasang otomatis ke SEMUA route api lewat middleware group.
        // Dinaikkan dari 60 -> 1000 karena scanner banyak device berbagi IP.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(1000)->by($request->ip());
        });

        // 🔥 FAST SCAN (scanner barcode)
        RateLimiter::for('fast-scan', function (Request $request) {
            return Limit::perMinute(2000)->by($request->ip());
        });
    }
}