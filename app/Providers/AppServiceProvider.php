<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\App\Services\Assistant\LlmClient::class, \App\Services\Assistant\GeminiClient::class);
    }

    public function boot(): void
    {
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Her yetki bir Gate olur; route'larda "can:orders.approve" gibi kullanılır.
        // Pasif kullanıcı hiçbir şey yapamaz.
        foreach (array_keys(Permissions::MAP) as $ability) {
            Gate::define($ability, fn (User $user) => $user->is_active && Permissions::allows($user->role, $ability));
        }
    }
}
