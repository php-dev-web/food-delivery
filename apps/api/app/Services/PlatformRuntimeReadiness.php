<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class PlatformRuntimeReadiness
{
    private const CACHE_KEY = 'platform-admin-runtime-readiness';

    private ?string $databaseFailureHint = null;

    /** @return array{environment:string,checked_at:string,checks:array<string,'ready'|'attention'|'unavailable'|'not_applicable'>,pending_migrations:int|null,database_hint:string|null} */
    public function inspect(bool $refresh = false): array
    {
        try {
            if ($refresh) {
                Cache::forget(self::CACHE_KEY);
            }

            return Cache::remember(self::CACHE_KEY, now()->addSeconds(30), fn (): array => $this->inspectNow());
        } catch (\Throwable) {
            return $this->inspectNow();
        }
    }

    /** @return array{environment:string,checked_at:string,checks:array<string,'ready'|'attention'|'unavailable'|'not_applicable'>,pending_migrations:int|null,database_hint:string|null} */
    private function inspectNow(): array
    {
        $this->databaseFailureHint = null;
        $queue = config('queue.connections.'.config('queue.default'), []);
        $mobileQueue = config('queue.connections.mobile-builds', []);
        $failedQueue = config('queue.failed', []);
        $mobileQueueIsDatabase = ($mobileQueue['driver'] ?? null) === 'database';
        $pendingMigrations = $this->pendingMigrationCount();

        return [
            'environment' => (string) app()->environment(),
            'checked_at' => now()->toIso8601String(),
            'checks' => [
                'database_connection' => $this->boolStatus($this->databaseIsAvailable()),
                'database_migrations' => $pendingMigrations === null ? 'unavailable' : $this->boolStatus($pendingMigrations === 0),
                'public_image_storage' => $this->boolStatus($this->publicMediaStorageIsAvailable()),
                'queue_backend' => $this->nullableBoolStatus($this->queueBackendIsAvailable()),
                'persistent_cache_locks' => $this->nullableBoolStatus($this->cacheLocksAreAvailable()),
                'queue_table' => ($queue['driver'] ?? null) === 'database' ? $this->nullableBoolStatus($this->databaseTableIsAvailable($queue)) : 'not_applicable',
                'mobile_build_queue_table' => $mobileQueueIsDatabase ? $this->nullableBoolStatus($this->databaseTableIsAvailable($mobileQueue)) : 'attention',
                'mobile_build_reservation_window' => $this->boolStatus((int) ($mobileQueue['retry_after'] ?? 0) > \App\Jobs\BuildMobileApp::TIMEOUT_SECONDS + 30),
                'failed_jobs_table' => in_array($failedQueue['driver'] ?? null, ['database', 'database-uuids'], true)
                    ? $this->nullableBoolStatus($this->databaseTableIsAvailable([
                        'connection' => $failedQueue['database'] ?? null,
                        'table' => $failedQueue['table'] ?? 'failed_jobs',
                    ]))
                    : 'not_applicable',
                'geocoder_endpoints' => $this->boolStatus($this->geocoderEndpointsAreReachable()),
            ],
            'pending_migrations' => $pendingMigrations,
            'database_hint' => $this->databaseFailureHint,
        ];
    }

    private function boolStatus(bool $ready): string
    {
        return $ready ? 'ready' : 'attention';
    }

    private function nullableBoolStatus(?bool $ready): string
    {
        return $ready === null ? 'unavailable' : $this->boolStatus($ready);
    }

    private function databaseIsAvailable(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable $exception) {
            $this->databaseFailureHint = $this->databaseConnectionFailureHint($exception);
            return false;
        }
    }

    private function databaseConnectionFailureHint(\Throwable $exception): string
    {
        if (!$exception instanceof \PDOException) {
            return 'Check the configured database driver and connection settings.';
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if (in_array($driverCode, [2002, 2003], true) || in_array($sqlState, ['08001', '08006'], true)) {
            return 'Database server could not be reached; check that it is running and the host/port are reachable.';
        }
        if (in_array($driverCode, [1044, 1045], true) || $sqlState === '28000') {
            return 'Database access was rejected; check the configured database user and its privileges.';
        }
        if ($driverCode === 1049) {
            return 'The configured database does not exist; create it or correct the database name.';
        }

        return 'Database connection failed; check the database driver, credentials and server configuration.';
    }

    private function publicMediaStorageIsAvailable(): bool
    {
        $publicDiskRoot = config('filesystems.disks.public.root');
        $linkedPublicPath = realpath(public_path('storage'));
        $diskRootPath = is_string($publicDiskRoot) ? realpath($publicDiskRoot) : false;

        return $linkedPublicPath !== false
            && $diskRootPath !== false
            && $linkedPublicPath === $diskRootPath
            && is_dir($diskRootPath)
            && is_readable($diskRootPath)
            && is_writable($diskRootPath);
    }

    private function queueBackendIsAvailable(): ?bool
    {
        try {
            Queue::connection()->size();

            return true;
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheLocksAreAvailable(): ?bool
    {
        try {
            $storeName = (string) config('cache.default', 'null');
            $driver = (string) config("cache.stores.{$storeName}.driver", $storeName);
            if (in_array($driver, ['array', 'null'], true) || !Cache::store()->getStore() instanceof LockProvider) {
                return false;
            }

            $lock = Cache::lock('runtime-preflight:'.bin2hex(random_bytes(12)), 5);
            if (!$lock->get()) {
                return false;
            }
            $lock->release();

            return true;
        } catch (\Throwable) {
            return null;
        }
    }

    private function databaseTableIsAvailable(array $connection): ?bool
    {
        try {
            return DB::connection($connection['connection'] ?? null)
                ->getSchemaBuilder()
                ->hasTable($connection['table'] ?? 'jobs');
        } catch (\Throwable) {
            return null;
        }
    }

    private function pendingMigrationCount(): ?int
    {
        try {
            $migrator = app(Migrator::class);
            $paths = array_merge($migrator->paths(), [database_path('migrations')]);
            $migrationFiles = $migrator->getMigrationFiles($paths);
            $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];

            return count(array_diff(array_keys($migrationFiles), $ran));
        } catch (\Throwable) {
            return null;
        }
    }

    private function geocoderEndpointsAreReachable(): bool
    {
        $geocoderUrl = rtrim((string) config('services.photon.url'), '/');
        if ($geocoderUrl === '') {
            return false;
        }

        $http = Http::withUserAgent('CafeDeliveryPlatform/1.0')
            ->withOptions(['proxy' => (string) (config('services.photon.proxy') ?? '')])
            ->connectTimeout(2)
            ->timeout(4);

        try {
            $reverseResponse = $http->get($geocoderUrl.'/reverse', ['lat' => 0, 'lon' => 0, 'limit' => 1]);
            if (!$reverseResponse->successful() || !is_array($reverseResponse->json('features'))) {
                return false;
            }

            $searchResponse = $http->get($geocoderUrl.'/api', ['q' => 'preflight', 'limit' => 1]);

            return $searchResponse->successful() && is_array($searchResponse->json('features'));
        } catch (\Throwable) {
            return false;
        }
    }
}
