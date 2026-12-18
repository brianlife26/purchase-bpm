<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
        // 允許公開檢視 Scramble 產出的 OpenAPI 3.1 互動文件（/docs/api）
        Gate::define('viewApiDocs', static fn (?User $user = null): bool => true);
    }
}
