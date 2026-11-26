<?php

namespace App\Support;

class PlatformHost
{
    public static function contains(string $hostname): bool
    {
        $frontendHost = parse_url((string) config('services.platform.frontend_url'), PHP_URL_HOST);
        $platformHost = is_string($frontendHost) ? DomainName::toAscii($frontendHost) : null;
        $normalizedHost = DomainName::toAscii($hostname);

        if ($platformHost === null || $normalizedHost === null) {
            return false;
        }

        return $normalizedHost === $platformHost
            || str_ends_with($normalizedHost, '.'.$platformHost);
    }
}
