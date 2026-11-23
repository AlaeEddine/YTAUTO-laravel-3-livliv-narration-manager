<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional shared-secret guard for the machine narration API. When
 * NARRATION_API_KEY is empty (local development) the API stays open;
 * the orchestrator sends the key via the configured auth header.
 */
class NarrationApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('narration.api.key', ''));

        if ($expected === '') {
            return $next($request);
        }

        $given = (string) ($request->header('X-Api-Key') ?: $request->bearerToken() ?: '');

        if ($given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
