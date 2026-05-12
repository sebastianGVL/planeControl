<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\CallLog::class);
        $this->app->singleton(\App\Services\FailureInjector::class);
        $this->app->singleton(\App\Services\LatencyProfile::class, function ($app) {
            $cfg = $app['config']['mock_gateway.latency'];
            return new \App\Services\LatencyProfile(
                fireAndForgetMs: (int) $cfg['fire_and_forget_ms'],
                awaitAckMinMs:   (int) $cfg['await_ack_min_ms'],
                awaitAckMaxMs:   (int) $cfg['await_ack_max_ms'],
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
