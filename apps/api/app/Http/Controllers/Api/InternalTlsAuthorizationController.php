<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\DomainName;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InternalTlsAuthorizationController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $domainName = DomainName::toAscii((string) $request->query('domain', ''));
        if ($domainName === null) {
            return response('', 404);
        }

        $frontendHost = parse_url((string) config('services.platform.frontend_url'), PHP_URL_HOST);
        $platformHost = is_string($frontendHost) ? DomainName::toAscii($frontendHost) : null;
        if ($platformHost !== null && hash_equals($platformHost, $domainName)) {
            return response('', 204);
        }

        if ($platformHost !== null && str_ends_with($domainName, '.'.$platformHost)) {
            $tenantSlug = substr($domainName, 0, -strlen('.'.$platformHost));
            if ($tenantSlug !== '' && !str_contains($tenantSlug, '.')) {
                $tenant = Tenant::query()
                    ->with('subscription')
                    ->where('slug', $tenantSlug)
                    ->first();

                if ($tenant?->hasPlatformAccess()) {
                    return response('', 204);
                }
            }
        }

        $domain = TenantDomain::query()
            ->with('tenant.subscription')
            ->where('domain', $domainName)
            ->where('status', 'active')
            ->first();

        if (!$domain?->tenant?->hasPlatformAccess()) {
            return response('', 404);
        }

        return response('', 204);
    }
}
