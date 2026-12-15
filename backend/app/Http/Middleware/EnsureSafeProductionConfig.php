<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * A live server must not show error details (they include database queries and password hashes)
 * or accept API calls from any website. Rather than serve unsafely, it answers 503 until fixed;
 * artisan commands keep working so the settings can be corrected.
 */
class EnsureSafeProductionConfig
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->isProduction() && ($problems = self::problems())) {
            Log::critical('Refusing requests: unsafe production settings.', ['problems' => $problems]);

            return response()->json(['message' => 'This site is being set up. Please try again later.'], 503);
        }

        return $next($request);
    }

    /** @return list<string> */
    public static function problems(): array
    {
        $origins = (array) config('cors.allowed_origins', []);

        return array_values(array_filter([
            config('app.debug') ? 'APP_DEBUG must be false.' : null,
            in_array('*', $origins, true) || $origins === [] ? 'Set CORS_ALLOWED_ORIGINS to the site’s own address.' : null,
        ]));
    }
}
