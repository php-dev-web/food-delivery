<?php

namespace App\Console\Commands;

use App\Models\MobileAppBuild;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PruneMobileBuildArtifacts extends Command
{
    protected $signature = 'mobile:prune-build-artifacts {--apply : Delete expired artifacts (production only)} {--limit=500 : Maximum build records to process per run (1–5000)}';

    protected $description = 'Preview or remove expired private mobile build artifacts';

    public function handle(): int
    {
        $retentionDays = config('services.mobile.artifact_retention_days');

        if (! is_int($retentionDays) || $retentionDays < 1 || $retentionDays > 3650) {
            $this->error('MOBILE_BUILD_ARTIFACT_RETENTION_DAYS must be an integer from 1 to 3650.');

            return self::FAILURE;
        }

        if ($this->option('apply') && ! app()->isProduction()) {
            $this->error('Artifact deletion is only allowed when APP_ENV=production.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);

        if ($limit === false) {
            $this->error('--limit must be an integer from 1 to 5000.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($retentionDays);
        $expired = MobileAppBuild::query()
            ->where('status', 'succeeded')
            ->whereNotNull('artifact_path')
            ->whereNotNull('finished_at')
            ->where('finished_at', '<=', $cutoff);
        $eligibleCount = (clone $expired)->count();

        if (! $this->option('apply')) {
            $bytes = (int) ((clone $expired)->sum('artifact_size'));
            $this->info("Dry run: {$eligibleCount} artifact(s), {$this->formatBytes($bytes)} eligible for removal (retention: {$retentionDays} days). No files or records were changed.");
            $this->line("Each apply run processes at most {$limit} records. Use --apply in APP_ENV=production to remove expired files.");

            return self::SUCCESS;
        }

        $disk = Storage::disk(config('services.mobile.build_disk', 'local'));
        $removed = 0;
        $failed = 0;
        $processed = 0;

        $expired->select(['id', 'tenant_id', 'status', 'artifact_path'])
            ->chunkById(100, function ($builds) use ($disk, $limit, &$removed, &$failed, &$processed): bool {
                foreach ($builds as $build) {
                    if ($processed >= $limit) {
                        return false;
                    }

                    $processed++;
                    $path = (string) $build->artifact_path;
                    $expectedDirectory = "mobile-builds/{$build->tenant_id}/{$build->id}/";

                    if (! str_starts_with($path, $expectedDirectory)
                        || str_contains($path, '..')
                        || str_contains($path, '\\')) {
                        $failed++;
                        $this->warn("Skipped build {$build->id}: artifact path is outside its private build directory.");

                        continue;
                    }

                    try {
                        if ($disk->exists($path) && ! $disk->delete($path) && $disk->exists($path)) {
                            throw new \RuntimeException('Artifact storage did not confirm deletion.');
                        }

                        $updated = MobileAppBuild::query()
                            ->whereKey($build->id)
                            ->where('status', 'succeeded')
                            ->where('artifact_path', $path)
                            ->update([
                                'status' => 'expired',
                                'artifact_path' => null,
                            ]);

                        if ($updated === 1) {
                            $removed++;
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        report($exception);
                        $this->warn("Could not remove artifact for build {$build->id}; it will be retried on the next run.");
                    }
                }

                return $processed < $limit;
            });

        $remaining = max(0, $eligibleCount - $processed);
        $this->info("Expired build artifacts removed: {$removed}; processed: {$processed}; remaining from initial count: {$remaining}.");

        if ($failed > 0) {
            $this->error("Artifact cleanup failed for {$failed} build(s); see application logs.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        $units = ['KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;

        foreach ($units as $unit) {
            $size /= 1024;

            if ($size < 1024 || $unit === 'TB') {
                return number_format($size, 1).' '.$unit;
            }
        }

        return number_format($size, 1).' TB';
    }
}
