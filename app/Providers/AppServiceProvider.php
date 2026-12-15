<?php

namespace App\Providers;

use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\Access::class);
        // These remember what they looked up for the current page.
        // RequireLogin clears that at the start of every request.
        $this->app->singleton(\App\Services\Matrix::class);
        $this->app->singleton(\App\Services\TaskBoard::class);
        $this->app->singleton(\App\Services\Training::class);
    }

    public function boot(): void
    {
        // The menu badge: how many tasks are waiting for the signed-in person.
        View::composer('layouts.app', function ($view) {
            $view->with('pending', app(\App\Services\TaskBoard::class)->count(tpm_user()));
        });

        // When the site is published under a folder (APP_URL=https://host/tpm-matrix),
        // every link and redirect must carry that folder, whatever the proxy forwards.
        if (self::basePath() !== '') {
            URL::forceRootUrl(rtrim(config('app.url'), '/'));
            if (str_starts_with(config('app.url'), 'https://')) {
                URL::forceScheme('https');
            }
        }
    }

    /** The folder part of APP_URL without slashes, e.g. "tpm-matrix" ('' when there is none). */
    public static function basePath(): string
    {
        return trim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/');
    }
}
