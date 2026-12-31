<?php

namespace App\Providers;

use App\Services\AI\Contracts\LlmProvider;
use App\Services\AI\Contracts\OcrProvider;
use App\Services\AI\LlmProviderFactory;
use App\Services\AI\OcrProviderFactory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OcrProvider::class, fn ($app) => OcrProviderFactory::make($app['config']));
        $this->app->singleton(LlmProvider::class, fn ($app) => LlmProviderFactory::make($app['config']));
    }

    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip());
        });
    }
}
