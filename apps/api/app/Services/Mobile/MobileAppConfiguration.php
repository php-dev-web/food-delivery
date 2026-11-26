<?php

namespace App\Services\Mobile;

use App\Models\Tenant;

class MobileAppConfiguration
{
    public function apiBaseFor(Tenant $tenant): ?string
    {
        $domain = $tenant->domains()
            ->where('status', 'active')
            ->orderByDesc('verified_at')
            ->value('domain');

        if (is_string($domain) && $domain !== '') {
            return 'https://'.$domain.'/api/v1';
        }

        $apiBase = rtrim(trim((string) config('services.mobile.api_base')), '/');
        if ($apiBase === '') {
            return null;
        }

        $parts = parse_url($apiBase);
        if (!$parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])) {
            return null;
        }

        return $apiBase;
    }
}

