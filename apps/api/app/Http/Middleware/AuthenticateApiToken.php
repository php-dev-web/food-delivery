<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    private const LAST_USED_UPDATE_INTERVAL_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();
        $token = $plainTextToken
            ? ApiToken::query()->with('user')->where('token_hash', hash('sha256', $plainTextToken))->first()
            : null;

        if (!$token || ($token->expires_at && $token->expires_at->isPast())) {
            return new JsonResponse(['message' => 'Не удалось подтвердить вход. Войдите снова.'], 401);
        }

        $now = now();
        if (!$token->last_used_at || $token->last_used_at->lte($now->copy()->subMinutes(self::LAST_USED_UPDATE_INTERVAL_MINUTES))) {
            $token->forceFill(['last_used_at' => $now])->save();
        }
        $request->setUserResolver(static fn () => $token->user);

        return $next($request);
    }
}
