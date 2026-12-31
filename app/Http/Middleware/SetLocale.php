<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    protected array $supported = ['en', 'ms'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->query('lang')
            ?: $request->header('Accept-Language')
            ?: $request->user('sanctum')?->locale
            ?: config('app.locale');

        $locale = strtolower(substr((string) $locale, 0, 2));

        if (in_array($locale, $this->supported, true)) {
            app()->setLocale($locale);
        }

        return $next($request);
    }
}
