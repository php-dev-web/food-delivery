<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireTenantAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Tenant::query()->with('subscription')->where('slug', $request->route('tenantSlug'))->where('is_active', true)->first();
        if (!$tenant) {
            return new JsonResponse(['message' => 'Компания не найдена.'], 404);
        }
        $membership = $request->user()?->tenants()->whereKey($tenant->id)->first();
        if (!$membership || !in_array($membership->pivot->role, ['owner', 'admin'], true)) {
            return new JsonResponse(['message' => 'Недостаточно прав для доступа к этой компании.'], 403);
        }
        if (!$tenant->hasPlatformAccess()) {
            return new JsonResponse(['message' => 'Доступ компании по тарифу не активен. Обратитесь к администратору платформы.', 'code' => 'subscription_inactive'], 402);
        }

        $request->attributes->set('currentTenant', $tenant);
        $request->attributes->set('tenantRole', $membership->pivot->role);

        return $next($request);
    }
}
