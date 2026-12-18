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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Poczta ustawiona w panelu (Ustawienia → Poczta) ma pierwszeństwo przed .env.
        \App\Services\Mail\PanelMailer::apply();
    }
}
