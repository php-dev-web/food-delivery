<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\BuildMobileApp;
use App\Models\MobileAppBuild;
use App\Models\Tenant;
use App\Services\Mobile\MobileBuildSigningConfiguration;
use App\Services\Mobile\MobileAppConfiguration;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MobileAppBuildController extends Controller
{
    public function index(Request $request, MobileBuildSigningConfiguration $signingConfiguration): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $artifactRetentionDays = $this->artifactRetentionDays();

        return response()->json([
            'release_available' => $signingConfiguration->androidReleaseAvailable(),
            'ios_release_available' => $signingConfiguration->iosReleaseAvailable(),
            'artifact_retention_days' => $artifactRetentionDays,
            'builds' => $tenant->mobileAppBuilds()
                ->latest()
                ->limit(20)
                ->get(['id', 'platform', 'build_type', 'status', 'artifact_name', 'artifact_size', 'started_at', 'finished_at', 'created_at'])
                ->map(function (MobileAppBuild $build) use ($artifactRetentionDays): MobileAppBuild {
                    $artifactExpiresAt = $build->status === 'succeeded'
                        ? $this->artifactExpiresAt($build, $artifactRetentionDays)
                        : null;
                    $artifactExpired = $build->status === 'succeeded' && $artifactExpiresAt?->lte(now());
                    if ($artifactExpired) {
                        $build->setAttribute('status', 'expired');
                    }
                    $build->setAttribute(
                        'error',
                        $build->status === 'failed'
                            ? 'Сборка не завершилась. Проверьте настройки build runner или обратитесь к администратору.'
                            : null,
                    );
                    $build->setAttribute(
                        'artifact_expires_at',
                        $artifactExpiresAt?->toIso8601String(),
                    );

                    return $build;
                }),
        ]);
    }

    public function store(Request $request, MobileAppConfiguration $mobileConfig, MobileBuildSigningConfiguration $signingConfiguration): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $data = $request->validate([
            'platform' => ['required', 'string', Rule::in(['android', 'ios'])],
            'build_type' => ['required', 'string', Rule::in(['preview', 'release'])],
        ]);

        if ($data['platform'] === 'ios' && $data['build_type'] !== 'release') {
            return response()->json(['message' => 'Для iOS доступна только подписанная release IPA сборка.'], 422);
        }

        if ($data['platform'] === 'android' && $data['build_type'] === 'release' && !$signingConfiguration->androidReleaseAvailable()) {
            return response()->json(['message' => 'Release AAB требует настроенный Android keystore и пароли в env API и build worker.'], 503);
        }

        if ($data['platform'] === 'ios' && !$signingConfiguration->iosReleaseAvailable()) {
            return response()->json(['message' => 'iOS сборки отключены. Настройте iOS signing и очередь mobile-ios на macOS runner в API и worker env.'], 503);
        }

        if (!$tenant->mobile_app_id || !$tenant->mobile_app_name) {
            return response()->json(['message' => 'Заполните название и ID приложения в настройках компании.'], 422);
        }

        if (!$mobileConfig->apiBaseFor($tenant)) {
            return response()->json(['message' => 'Проверьте custom domain компании или настройте MOBILE_PUBLIC_API_BASE с публичным HTTPS API URL на сервере.'], 503);
        }

        $build = DB::transaction(function () use ($tenant, $request, $data): MobileAppBuild {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            if ($lockedTenant->mobileAppBuilds()->whereIn('status', ['queued', 'preparing', 'building'])->exists()) {
                abort(409, 'У этой компании уже выполняется или ожидает сборка.');
            }

            return MobileAppBuild::query()->create([
                'tenant_id' => $tenant->id,
                'requested_by' => $request->user()->id,
                'platform' => $data['platform'],
                'build_type' => $data['build_type'],
                'status' => 'queued',
            ]);
        });

        try {
            $queue = $data['platform'] === 'ios' ? 'mobile-ios' : 'mobile-builds';
            BuildMobileApp::dispatch($build->id)
                ->onConnection('mobile-builds')
                ->onQueue($queue);
        } catch (Throwable $exception) {
            $build->update([
                'status' => 'failed',
                'error' => 'Не удалось поставить сборку в очередь. Обратитесь к администратору платформы.',
                'finished_at' => now(),
            ]);
            report($exception);

            return response()->json(['message' => 'Очередь сборок сейчас недоступна.'], 503);
        }

        return response()->json(['build' => $build], 202);
    }

    public function download(Request $request, string $tenantSlug, string $buildId): StreamedResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $build = $tenant->mobileAppBuilds()->whereKey($buildId)->firstOrFail();
        $disk = Storage::disk(config('services.mobile.build_disk', 'local'));
        abort_unless($build->status === 'succeeded' && $build->artifact_path, 404);
        abort_if(
            $this->artifactExpiresAt($build, $this->artifactRetentionDays())?->lte(now()),
            410,
            'Срок хранения сборки истёк. Запустите новую сборку.',
        );
        abort_unless($disk->exists($build->artifact_path), 404);

        $extension = match ([$build->platform, $build->build_type]) {
            ['android', 'release'] => 'aab',
            ['android', 'preview'] => 'apk',
            ['ios', 'release'] => 'ipa',
            default => abort(404),
        };
        $filename = Str::slug((string) $tenant->mobile_app_name).'-'.$build->platform.'-'.$build->build_type.'.'.$extension;

        return $disk->download($build->artifact_path, $filename, [
            'Content-Type' => $extension === 'apk' ? 'application/vnd.android.package-archive' : 'application/octet-stream',
        ]);
    }

    private function artifactRetentionDays(): ?int
    {
        $days = config('services.mobile.artifact_retention_days');

        return is_int($days) && $days >= 1 && $days <= 3650 ? $days : null;
    }

    private function artifactExpiresAt(MobileAppBuild $build, ?int $retentionDays): ?Carbon
    {
        if ($retentionDays === null || !$build->finished_at) {
            return null;
        }

        return $build->finished_at->copy()->addDays($retentionDays);
    }

}

