<?php

namespace App\Console\Commands;

use App\Services\Mobile\MobileBuildSigningConfiguration;
use App\Services\PlatformIntegrationConfiguration;
use App\Services\PlatformRuntimeConfiguration;
use App\Services\PlatformRuntimeReadiness;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

class RuntimePreflight extends Command
{
    protected $signature = 'runtime:preflight';

    protected $description = 'Check platform runtime configuration before deployment';

    private bool $hasFailures = false;

    public function handle(
        MobileBuildSigningConfiguration $signingConfiguration,
        PlatformIntegrationConfiguration $integrationConfiguration,
        PlatformRuntimeConfiguration $runtimeConfiguration,
        PlatformRuntimeReadiness $readiness,
    ): int
    {
        $production = app()->isProduction();
        $environment = (string) app()->environment();
        $productionChecks = $runtimeConfiguration->productionChecks($integrationConfiguration);
        $runtime = $readiness->inspect(refresh: true);
        $runtimeChecks = $runtime['checks'];

        $this->components->twoColumnDetail('Application environment', $environment);

        $this->check('Application encryption keys', $this->applicationEncryptionKeysAreValid(), true);
        $this->checkForProduction('Protected environment secrets', $this->environmentFilePermissionsAreSafe(), $production, $environment);
        $this->checkForProduction('Debug mode disabled', $productionChecks['debug_disabled'], $production, $environment);
        $this->checkForProduction('Bounded log retention', $this->applicationLoggingIsBounded(), $production, $environment);
        $this->checkForProduction('HTTPS application URL', $productionChecks['app_url_https'], $production, $environment);
        $this->checkForProduction('HTTPS platform frontend URL', $productionChecks['platform_frontend_url_https'], $production, $environment);
        $this->checkForProduction('Trusted proxy configuration', $this->trustedProxyConfigurationIsValid(), $production, $environment);
        $geocoderConfigured = $integrationConfiguration->reverseGeocoderIsConfigured();
        $this->check('Geocoder configuration', $geocoderConfigured, true);
        $secureGeocoderTransport = $productionChecks['geocoder_transport_secure'];
        $this->checkForProduction('Secure geocoder transport', $secureGeocoderTransport, $production, $environment);
        if ($production && !$secureGeocoderTransport) {
            $this->line('  Use HTTPS for a remote geocoder. Plain HTTP is allowed only for Photon on this host via loopback.');
        }
        $usesPublicPhotonDemo = $integrationConfiguration->reverseGeocoderUsesPublicDemoEndpoint();
        $this->checkForProduction('Production geocoder endpoint', $productionChecks['production_geocoder_endpoint'], $production, $environment);
        $geocoderReachable = $geocoderConfigured ? $runtimeChecks['geocoder_endpoints'] === 'ready' : null;
        if ($geocoderReachable === true) {
            $this->check('Geocoder search and reverse endpoints', true, true);
        } elseif ($production) {
            $this->check('Geocoder search and reverse endpoints', false, true);
        } else {
            $this->components->twoColumnDetail('Geocoder search and reverse endpoints', '<fg=yellow>UNAVAILABLE</>');
        }
        if ($geocoderReachable !== true) {
            $this->line('  Check outbound network access or the private Photon service; keep the geocoder listener private.');
        }
        if ($production && $usesPublicPhotonDemo) {
            $this->components->twoColumnDetail('Public Photon demo endpoint', '<fg=yellow>CAUTION</>');
            $this->line('  Production preflight requires a private or supported Photon-compatible endpoint; the shared demo may be throttled and has no availability guarantee.');
        }
        $databaseAvailable = $runtimeChecks['database_connection'] === 'ready';
        $this->check('Database connection', $databaseAvailable, true);
        if (!$databaseAvailable && $runtime['database_hint'] !== null) {
            $this->line('  '.$runtime['database_hint']);
        }
        $this->check('Public cafe image storage', $runtimeChecks['public_image_storage'] === 'ready', true);
        $this->checkForProduction('Persistent queue', $productionChecks['persistent_queue'], $production, $environment);
        $this->checkAvailability('Queue backend', $this->availabilityFromRuntimeStatus($runtimeChecks['queue_backend']), true);
        $this->checkAvailability('Persistent cache locks', $this->availabilityFromRuntimeStatus($runtimeChecks['persistent_cache_locks']), true);
        $orderRetentionIsConfigured = $productionChecks['order_personal_data_retention'];
        $this->checkForProduction('Order personal-data retention', $orderRetentionIsConfigured, $production, $environment);
        if ($production && !$orderRetentionIsConfigured) {
            $this->line('  Set ORDER_PERSONAL_DATA_RETENTION_DAYS after approving how the policy applies to database backups.');
        }
        $mobileArtifactRetentionDays = config('services.mobile.artifact_retention_days');
        $mobileArtifactRetentionIsConfigured = is_int($mobileArtifactRetentionDays)
            && $mobileArtifactRetentionDays >= 1
            && $mobileArtifactRetentionDays <= 3650;
        $this->checkForProduction('Mobile build-artifact retention', $mobileArtifactRetentionIsConfigured, $production, $environment);
        if ($production && !$mobileArtifactRetentionIsConfigured) {
            $this->line('  Set MOBILE_BUILD_ARTIFACT_RETENTION_DAYS to a whole number from 1 to 3650.');
        }
        $this->checkMigrationStatus($runtime['pending_migrations']);
        $queue = config('queue.connections.'.config('queue.default'), []);
        if (($queue['driver'] ?? null) === 'database') {
            $this->checkAvailability('Database queue table', $this->availabilityFromRuntimeStatus($runtimeChecks['queue_table']), true);
        }
        $this->checkAvailability('Mobile build queue table', $this->availabilityFromRuntimeStatus($runtimeChecks['mobile_build_queue_table']), $production);
        $this->check('Mobile build reservation window', $runtimeChecks['mobile_build_reservation_window'] === 'ready', $production);
        $failedQueue = config('queue.failed', []);
        if (in_array($failedQueue['driver'] ?? null, ['database', 'database-uuids'], true)) {
            $this->checkAvailability('Failed jobs table', $this->availabilityFromRuntimeStatus($runtimeChecks['failed_jobs_table']), true);
        }
        $mailIssues = $integrationConfiguration->mailConfigurationIssues();
        $this->checkForProduction('Mail transport', $mailIssues === [], $production, $environment);
        if ($production) {
            foreach ($mailIssues as $issue) {
                $this->line('  '.$issue);
            }
        }
        $this->check('Platform domain target', $integrationConfiguration->platformDomainTargetIsConfigured(), false);
        $this->check('YooKassa checkout', $integrationConfiguration->yookassaIsConfigured(), false);
        $this->check('iikoCloud credentials', $integrationConfiguration->iikoIsConfigured(), false);
        $this->check('Android release signing configuration', $signingConfiguration->androidReleaseAvailable(), false);
        $this->check('iOS release signing configuration', $signingConfiguration->iosReleaseAvailable(), false);

        if ($this->hasFailures) {
            $this->newLine();
            $this->error('Required runtime checks failed. Fix them before serving production traffic.');

            return self::FAILURE;
        }

        $this->newLine();
        if ($production) {
            $this->info('Required production runtime checks passed. Review optional integrations before enabling them.');
        } else {
            $this->warn("Runtime checks passed for APP_ENV={$environment}; production-only checks were skipped. This is not a production readiness sign-off.");
        }

        return self::SUCCESS;
    }

    private function availabilityFromRuntimeStatus(string $status): ?bool
    {
        return match ($status) {
            'ready' => true,
            'attention' => false,
            default => null,
        };
    }

    private function applicationEncryptionKeysAreValid(): bool
    {
        $cipher = (string) config('app.cipher');
        $keys = array_merge(
            [(string) config('app.key')],
            config('app.previous_keys', []),
        );

        if (!$keys[0]) {
            return false;
        }

        foreach ($keys as $key) {
            if (!is_string($key) || $key === '') {
                return false;
            }
            if (str_starts_with($key, 'base64:')) {
                $key = base64_decode(substr($key, 7));
            }
            if (!is_string($key) || !Encrypter::supported($key, $cipher)) {
                return false;
            }
        }

        return true;
    }

    private function environmentFilePermissionsAreSafe(): bool
    {
        $environmentFile = base_path('.env');
        if (!file_exists($environmentFile)) {
            // Deployments may inject secrets through the process environment or
            // a secret manager instead of storing a plaintext .env file.
            return true;
        }

        $permissions = @fileperms($environmentFile);
        if ($permissions === false || (($permissions & 0137) !== 0)) {
            return false;
        }

        $resolvedEnvironmentFile = realpath($environmentFile);
        $resolvedPublicPath = realpath(public_path());
        if ($resolvedEnvironmentFile === false || $resolvedPublicPath === false) {
            return false;
        }

        $publicPrefix = rtrim($resolvedPublicPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return !str_starts_with($resolvedEnvironmentFile, $publicPrefix);
    }

    private function applicationLoggingIsBounded(): bool
    {
        $default = config('logging.default', 'stack');

        return is_string($default) && $this->loggingChannelIsBounded($default, []);
    }

    /** @param array<string, true> $visited */
    private function loggingChannelIsBounded(string $name, array $visited): bool
    {
        if (isset($visited[$name])) {
            return false;
        }
        $visited[$name] = true;
        $channel = config('logging.channels.'.$name);
        if (!is_array($channel)) {
            return false;
        }

        $driver = $channel['driver'] ?? null;
        if (in_array($driver, ['daily', 'monthly'], true)) {
            return (int) ($channel['max_files'] ?? $channel['days'] ?? 0) > 0;
        }
        if ($driver === 'stack') {
            $channels = $channel['channels'] ?? [];
            if (!is_array($channels) || $channels === []) {
                return false;
            }

            foreach ($channels as $nestedChannel) {
                if (!is_string($nestedChannel) || !$this->loggingChannelIsBounded($nestedChannel, $visited)) {
                    return false;
                }
            }

            return true;
        }

        return in_array($driver, ['stderr', 'syslog', 'errorlog', 'slack'], true);
    }

    private function trustedProxyConfigurationIsValid(): bool
    {
        $proxies = config('trustedproxy.proxies', []);
        if (!is_array($proxies)) {
            return false;
        }

        foreach ($proxies as $proxy) {
            if (!is_string($proxy) || trim($proxy) === '' || in_array(trim($proxy), ['*', '**'], true)) {
                return false;
            }

            [$address, $mask] = array_pad(explode('/', trim($proxy), 2), 2, null);
            $address = trim($address);
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return false;
            }

            if ($mask !== null) {
                $maximumMask = str_contains($address, ':') ? 128 : 32;
                if (!ctype_digit($mask) || (int) $mask < 1 || (int) $mask > $maximumMask) {
                    return false;
                }
            }
        }

        return true;
    }

    private function checkMigrationStatus(?int $pending): void
    {
        if ($pending === null) {
            $this->components->twoColumnDetail('Database migrations', '<fg=yellow>UNAVAILABLE</>');
            $this->hasFailures = true;

            return;
        }

        if ($pending === 0) {
            $this->check('Database migrations', true, true);

            return;
        }

        $this->components->twoColumnDetail('Database migrations', '<fg=red>'.$pending.' pending</>');
        $this->hasFailures = true;
    }

    private function check(string $label, bool $passed, bool $required): void
    {
        if ($passed) {
            $this->components->twoColumnDetail($label, '<fg=green>OK</>');

            return;
        }

        $this->components->twoColumnDetail(
            $label,
            $required ? '<fg=red>FAIL</>' : '<fg=yellow>NOT CONFIGURED</>',
        );

        if ($required) {
            $this->hasFailures = true;
        }
    }

    private function checkForProduction(string $label, bool $passed, bool $production, string $environment): void
    {
        if (!$production) {
            $this->components->twoColumnDetail($label, '<fg=yellow>SKIPPED (APP_ENV='.$environment.')</>');

            return;
        }

        $this->check($label, $passed, true);
    }

    private function checkAvailability(string $label, ?bool $available, bool $required): void
    {
        if ($available !== null) {
            $this->check($label, $available, $required);

            return;
        }

        $this->components->twoColumnDetail($label, '<fg=yellow>UNAVAILABLE</>');
        if ($required) {
            $this->hasFailures = true;
        }
    }
}
