<?php

namespace App\Services;

class PlatformRuntimeConfiguration
{
    /** @return array<string, bool> */
    public function productionChecks(PlatformIntegrationConfiguration $integrations): array
    {
        $retentionDays = config('services.orders.personal_data_retention_days');

        return [
            'debug_disabled' => !config('app.debug'),
            'app_url_https' => $this->isHttpsUrl(config('app.url')),
            'platform_frontend_url_https' => $this->isHttpsUrl(config('services.platform.frontend_url')),
            'geocoder_transport_secure' => $integrations->reverseGeocoderTransportIsSecure(),
            'production_geocoder_endpoint' => $integrations->reverseGeocoderIsConfigured()
                && !$integrations->reverseGeocoderUsesPublicDemoEndpoint(),
            'persistent_queue' => config('queue.default') !== 'sync',
            'order_personal_data_retention' => is_int($retentionDays) && $retentionDays >= 1 && $retentionDays <= 3650,
        ];
    }

    private function isHttpsUrl(mixed $url): bool
    {
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && filled($parts['host'] ?? null);
    }
}
