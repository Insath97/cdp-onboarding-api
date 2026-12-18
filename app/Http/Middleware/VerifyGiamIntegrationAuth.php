<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyGiamIntegrationAuth
{
    // GIAM sends: Authorization: Bearer <client secret> (or X-API-Key)
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('giam.integration_key');
        $given = (string) ($request->bearerToken() ?? $request->header('X-API-Key') ?? '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthorized GIAM request.'], 401);
        }

        return $next($request);
    }
}
