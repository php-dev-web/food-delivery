<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\PlatformIntegrationConfiguration;
use App\Services\Subscription\TenantPlanLimits;
use App\Support\DomainName;
use App\Support\PlatformHost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantDomainController extends Controller
{
    public function index(Request $request, PlatformIntegrationConfiguration $platformConfiguration): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json([
            'domains' => $tenant->domains()->orderBy('domain')->get(),
            'domain_target_configured' => $platformConfiguration->platformDomainTargetIsConfigured(),
        ]);
    }

    public function store(Request $request, TenantPlanLimits $planLimits, PlatformIntegrationConfiguration $platformConfiguration): JsonResponse
    {
        if (!$platformConfiguration->platformDomainTargetIsConfigured()) {
            return response()->json(['message' => 'Подключение собственных доменов пока не настроено администратором платформы. Обратитесь к администратору.'], 503);
        }

        $domainInput = $request->input('domain');
        if (is_string($domainInput)) {
            $request->merge(['domain' => DomainName::toAscii($domainInput) ?? $domainInput]);
        }
        $data = $request->validate([
            'domain' => [
                'required', 'string', 'max:253',
                'regex:/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/i',
                'unique:tenant_domains,domain',
            ],
        ], [
            'domain.unique' => 'Этот домен уже подключён к компании.',
        ]);
        $domainName = mb_strtolower(rtrim($data['domain'], '.'));
        if (PlatformHost::contains($domainName)) {
            throw ValidationException::withMessages([
                'domain' => 'Корневой домен платформы и его поддомены нельзя подключить к кафе.',
            ]);
        }
        $token = Str::random(48);
        $tenant = $request->attributes->get('currentTenant');
        try {
            $domain = DB::transaction(function () use ($tenant, $domainName, $token, $planLimits) {
                $lockedTenant = Tenant::query()->with('subscription')->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                $planLimits->ensureCanAdd($lockedTenant, 'max_domains', $lockedTenant->domains()->count());

                return $lockedTenant->domains()->create([
                    'domain' => $domainName,
                    'verification_token_hash' => hash('sha256', $token),
                    'status' => 'pending',
                ]);
            });
        } catch (QueryException $exception) {
            $isUniqueViolation = ($exception->errorInfo[0] ?? null) === '23000';
            if ($isUniqueViolation && TenantDomain::query()->where('domain', $domainName)->exists()) {
                throw ValidationException::withMessages(['domain' => 'Этот домен уже подключён к компании.']);
            }

            throw $exception;
        }

        return response()->json([
            'domain' => ['id' => $domain->id, 'domain' => $domain->domain, 'status' => $domain->status],
            'dns' => $this->verificationDnsInstructions($domain, $token),
            'message' => 'Добавьте TXT-запись, дождитесь её распространения и запустите проверку домена.',
        ], 201);
    }

    public function renewVerificationInstructions(
        Request $request,
        string $tenantSlug,
        string $domainId,
        PlatformIntegrationConfiguration $platformConfiguration,
    ): JsonResponse {
        if (!$platformConfiguration->platformDomainTargetIsConfigured()) {
            return response()->json(['message' => 'Подключение собственных доменов пока не настроено администратором платформы.'], 503);
        }

        $tenant = $request->attributes->get('currentTenant');
        [$domain, $token] = DB::transaction(function () use ($tenant, $domainId): array {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $domain = $lockedTenant->domains()->whereKey($domainId)->lockForUpdate()->firstOrFail();
            if ($domain->status !== 'pending') {
                throw ValidationException::withMessages(['domain' => 'Подтверждённому домену новая TXT-инструкция не нужна.']);
            }

            $token = Str::random(48);
            $domain->update(['verification_token_hash' => hash('sha256', $token)]);

            return [$domain->refresh(), $token];
        });

        return response()->json([
            'dns' => $this->verificationDnsInstructions($domain, $token),
            'message' => 'Новый TXT-токен создан. Предыдущее значение больше не подтверждает домен.',
        ]);
    }

    public function verify(Request $request, string $tenantSlug, string $domainId): JsonResponse
    {
        $domain = $request->attributes->get('currentTenant')->domains()->whereKey($domainId)->firstOrFail();
        if (PlatformHost::contains($domain->domain)) {
            throw ValidationException::withMessages([
                'domain' => 'Корневой домен платформы и его поддомены нельзя подключить к кафе.',
            ]);
        }
        $recordName = '_eda-verification.'.$domain->domain;
        $expectedTokenHash = $domain->verification_token_hash;
        $records = function_exists('dns_get_record') ? @dns_get_record($recordName, DNS_TXT) : false;
        $verified = collect($records ?: [])->contains(function (array $record) use ($domain): bool {
            $value = $record['txt'] ?? implode('', $record['entries'] ?? []);
            return hash_equals($domain->verification_token_hash, hash('sha256', (string) $value));
        });

        if (!$verified) {
            return response()->json([
                'message' => 'TXT-запись пока не найдена или её значение не совпало.',
                'record' => ['type' => 'TXT', 'host' => $recordName],
            ], 422);
        }

        $tenant = $request->attributes->get('currentTenant');
        $domain = DB::transaction(function () use ($tenant, $domainId, $expectedTokenHash): TenantDomain {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $lockedDomain = $lockedTenant->domains()->whereKey($domainId)->lockForUpdate()->firstOrFail();
            if ($lockedDomain->status !== 'pending') {
                return $lockedDomain;
            }
            if (!hash_equals($lockedDomain->verification_token_hash, $expectedTokenHash)) {
                throw ValidationException::withMessages(['domain' => 'TXT-инструкция изменилась во время проверки. Загрузите новую и повторите проверку.']);
            }

            $lockedDomain->update(['status' => 'active', 'verified_at' => now()]);

            return $lockedDomain->refresh();
        });

        return response()->json(['domain' => ['id' => $domain->id, 'domain' => $domain->domain, 'status' => $domain->status]]);
    }

    public function destroy(Request $request, string $tenantSlug, string $domainId): JsonResponse
    {
        $request->attributes->get('currentTenant')->domains()->whereKey($domainId)->firstOrFail()->delete();

        return response()->json([], 204);
    }

    private function verificationDnsInstructions(TenantDomain $domain, string $token): array
    {
        return [
            'domain_id' => $domain->id,
            'domain' => $domain->domain,
            'record_type' => 'TXT',
            'host' => '_eda-verification.'.$domain->domain,
            'value' => $token,
            'target' => config('services.platform_domain_target'),
        ];
    }
}
