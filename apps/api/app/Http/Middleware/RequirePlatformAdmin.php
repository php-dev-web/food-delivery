<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->is_platform_admin) {
            return new JsonResponse(['message' => 'Недостаточно прав для доступа к панели платформы.'], 403);
        }

        return $next($request);
    }
}
