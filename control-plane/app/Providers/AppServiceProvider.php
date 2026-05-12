<?php

namespace App\Providers;

use Illuminate\Http\Resources\Json\JsonResource;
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
        JsonResource::withoutWrapping();

        $this->app->terminating(function () {
            if ($this->app->resolved(\App\Infrastructure\Audit\BufferedAuditWriter::class)) {
                $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();
            }
        });
    }
}
