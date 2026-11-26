<?php

namespace App\Services\Mobile;

class MobileBuildSigningConfiguration
{
    public function androidSigning(): array
    {
        $signing = config('services.mobile.android_signing', []);

        return is_array($signing) ? $signing : [];
    }

    public function iosSigning(): array
    {
        $signing = config('services.mobile.ios_signing', []);

        return is_array($signing) ? $signing : [];
    }

    public function androidReleaseAvailable(): bool
    {
        if (!$this->androidReleaseConfigurationIsPresent()) {
            return false;
        }

        $signing = $this->androidSigning();
        $keystorePath = (string) ($signing['keystore_path'] ?? '');

        return is_file($keystorePath) && is_readable($keystorePath);
    }

    public function androidReleaseConfigurationIsPresent(): bool
    {
        $signing = $this->androidSigning();
        foreach (['keystore_path', 'keystore_password', 'key_alias', 'key_password'] as $key) {
            if (!is_string($signing[$key] ?? null) || trim($signing[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    public function iosReleaseAvailable(): bool
    {
        $signing = $this->iosSigning();
        if (!($signing['enabled'] ?? false)) {
            return false;
        }

        foreach (['team_id', 'provisioning_profile_template', 'signing_identity'] as $key) {
            if (!is_string($signing[$key] ?? null) || trim($signing[$key]) === '') {
                return false;
            }
        }

        return str_contains($signing['provisioning_profile_template'], '{bundle_id}')
            && in_array($signing['export_method'] ?? null, ['app-store-connect', 'ad-hoc', 'enterprise', 'development'], true);
    }
}
