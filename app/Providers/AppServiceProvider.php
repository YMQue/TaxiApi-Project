<?php

namespace App\Providers;

use App\Models\Admin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // حماية الـ dev: تكشف الأعمدة الغلط فوراً بدل ما تتجاهلها بصمت
       Model::shouldBeStrict(! app()->isProduction());
       

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('otp_send', function (Request $request) {
            return [
                Limit::perMinute(3)->by('phone:' . $request->input('phone', $request->ip())),
                Limit::perMinute(10)->by('ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('otp_verify', function (Request $request) {
            return [
                Limit::perMinute(10)->by('phone:' . $request->input('phone', $request->ip())),
                Limit::perMinute(30)->by('ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('driver-location', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        Relation::enforceMorphMap([
            'admin'      => Admin::class,
            'rider'      => \App\Models\User::class,
            'driver'     => \App\Models\Driver::class,
            'ride'       => \App\Models\Ride::class,
            'topup'      => \App\Models\TopupRequest::class,
            'withdrawal' => \App\Models\WithdrawalRequest::class,
        ]);
    }
}