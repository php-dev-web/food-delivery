<?php

namespace App\Http\Middleware;

use App\Models\TenantDomain;
use App\Support\DomainName;
use App\Support\PlatformHost;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantFromHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = DomainName::toAscii($request->getHost());
        if ($host === null || PlatformHost::contains($host)) {
            return new JsonResponse(['message' => 'Домен не привязан к активной компании.'], 404);
        }
        $domain = TenantDomain::query()
            ->with('tenant.subscription')
            ->where('domain', $host)
            ->where('status', 'active')
            ->first();

        if (!$domain || !$domain->tenant?->hasPlatformAccess()) {
            return new JsonResponse(['message' => 'Домен не привязан к активной компании.'], 404);
        }

        $request->attributes->set('currentTenant', $domain->tenant);

        return $next($request);
    }
}
