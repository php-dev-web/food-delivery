<?php

namespace App\Services;

class PlatformIntegrationConfiguration
{
    public function reverseGeocoderUsesPublicDemoEndpoint(): bool
    {
        $host = parse_url(trim((string) config('services.photon.url', '')), PHP_URL_HOST);

        return is_string($host) && strtolower(rtrim($host, '.')) === 'photon.komoot.io';
    }

    public function reverseGeocoderIsConfigured(): bool
    {
        $url = trim((string) config('services.photon.url', ''));
        $parts = parse_url($url);
        if (!is_array($parts)
            || !filter_var($url, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host'])) {
            return false;
        }

        $proxy = trim((string) config('services.photon.proxy', ''));
        if ($proxy === '') {
            return true;
        }

        $proxyParts = parse_url($proxy);

        return is_array($proxyParts)
            && filter_var($proxy, FILTER_VALIDATE_URL)
            && in_array(strtolower((string) ($proxyParts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($proxyParts['host']);
    }

    public function reverseGeocoderTransportIsSecure(): bool
    {
        $parts = parse_url(trim((string) config('services.photon.url', '')));
        if (!is_array($parts)) {
            return false;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) === 'https') {
            return true;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'http') {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === 'localhost') {
            return true;
        }

        $address = inet_pton($host);
        if ($address === false) {
            return false;
        }

        return (strlen($address) === 4 && ord($address[0]) === 127)
            || (strlen($address) === 16 && $address === str_repeat("\0", 15)."\1");
    }

    public function mailIsConfigured(): bool
    {
        return $this->mailConfigurationIssues() === [];
    }

    /** @return list<string> Safe setup hints that never include configured values. */
    public function mailConfigurationIssues(): array
    {
        $issues = [];
        if (config('mail.default') !== 'smtp') {
            $issues[] = 'MAIL_MAILER must be smtp.';
        }

        $smtp = config('mail.mailers.smtp', []);
        $rawTimeout = $smtp['timeout'] ?? null;
        $timeout = is_numeric($rawTimeout) ? (float) $rawTimeout : 0;
        $mailUrl = trim((string) ($smtp['url'] ?? ''));
        $fromAddress = strtolower((string) config('mail.from.address'));
        $fromDomain = substr(strrchr($fromAddress, '@') ?: '', 1);

        if ($mailUrl !== '') {
            $parts = parse_url($mailUrl);
            if (!is_array($parts)
                || filter_var($mailUrl, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['smtp', 'smtps'], true)
                || blank($parts['host'] ?? null)
                || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
                $issues[] = 'MAIL_URL must be a valid smtp:// or smtps:// URL.';
            }
        } else {
            if (blank($smtp['host'] ?? null)) {
                $issues[] = 'Set MAIL_HOST to the SMTP server hostname.';
            }

            $port = filter_var($smtp['port'] ?? null, FILTER_VALIDATE_INT);
            if ($port === false || $port < 1 || $port > 65535) {
                $issues[] = 'Set MAIL_PORT to a number from 1 to 65535.';
            }

            $scheme = strtolower(trim((string) ($smtp['scheme'] ?? '')));
            if ($scheme !== '' && !in_array($scheme, ['smtp', 'smtps'], true)) {
                $issues[] = 'MAIL_SCHEME must be empty, smtp, or smtps.';
            }
        }

        if ($timeout <= 0 || $timeout > 120) {
            $issues[] = 'Set MAIL_TIMEOUT to a value from 1 to 120 seconds.';
        }

        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false
            || in_array($fromDomain, ['example.com', 'example.net', 'example.org', 'example.test', 'localhost'], true)) {
            $issues[] = 'Set MAIL_FROM_ADDRESS to a valid, non-placeholder sender address.';
        }

        return $issues;
    }

    public function platformDomainTargetIsConfigured(): bool
    {
        return filled(config('services.platform_domain_target'));
    }

    public function yookassaIsConfigured(): bool
    {
        $returnUrl = parse_url((string) config('services.billing.return_url'));

        return filled(config('services.billing.yookassa.shop_id'))
            && filled(config('services.billing.yookassa.secret_key'))
            && is_array($returnUrl)
            && ($returnUrl['scheme'] ?? null) === 'https'
            && filled($returnUrl['host'] ?? null);
    }

    public function iikoIsConfigured(): bool
    {
        return filled(config('services.iiko.app_id')) && filled(config('services.iiko.client_secret'));
    }
}
