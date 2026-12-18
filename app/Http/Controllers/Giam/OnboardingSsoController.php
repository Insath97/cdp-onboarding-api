<?php

namespace App\Http\Controllers\Giam;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OnboardingSsoController extends Controller
{
    // POST /api/v1/sso/exchange   body: { "code": "<code from GIAM>" }
    public function exchange(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string']);

        try {
            $giam = Http::timeout(5)->acceptJson()->post(rtrim((string) config('giam.base_url'), '/') . '/api/v1/sso/token', [
                'code' => $request->input('code'),
                'client_id' => config('giam.client_id'),
                'client_secret' => config('giam.client_secret'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('GIAM SSO token exchange unreachable.', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'GIAM sign-in service is unavailable.'], 502);
        }

        if (! $giam->successful()) {
            return response()->json(['message' => 'GIAM rejected the sign-in code.'], 401);
        }

        $giamUserId = $giam->json('user.giam_user_id') ?? $giam->json('user.id') ?? $giam->json('giam_user_id');

        $user = $giamUserId ? User::where('giam_user_id', $giamUserId)->first() : null;
        if (! $user || ! $user->canLogin()) {
            return response()->json(['message' => 'No active Onboarding account for this GIAM user.'], 403);
        }

        // Mirror local login policy (AuthController): a role-less account
        // must not receive a token.
        if (! $user->roles()->exists()) {
            return response()->json(['message' => 'No Onboarding role assigned. Please contact Super Admin.'], 403);
        }

        $token = Auth::guard('api')->login($user);
        $user->updateLastLogin($request->ip());

        $payloadUser = [
            'id' => $user->id,
            'name' => $user->name,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getAllPermissions()->pluck('name'),
        ];

        // The existing frontend authenticates via the HttpOnly `auth_token`
        // cookie (see AuthController::login); the GIAM spec frontend reads
        // `token` from the body. Issue both, under the same cookie settings.
        $cookie = cookie(
            config('jwt.cookie_key_name', 'auth_token'),
            $token,
            60 * 24 * 7,
            '/',
            null,
            true,
            true,
            false,
            'lax'
        );

        return response()->json([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => (int) config('jwt.ttl') * 60,
            'user' => $payloadUser,
            'data' => [
                'token' => $token,
                'token_type' => 'bearer',
                'expires_in' => (int) config('jwt.ttl') * 60,
                'user' => $payloadUser,
            ],
        ])->cookie($cookie);
    }
}
