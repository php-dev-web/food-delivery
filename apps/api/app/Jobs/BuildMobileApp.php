<?php

namespace App\Jobs;

use App\Models\MobileAppBuild;
use App\Services\Mobile\MobileBuildSigningConfiguration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

class BuildMobileApp implements ShouldQueue
{
    public const TIMEOUT_SECONDS = 7200;

    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = self::TIMEOUT_SECONDS;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $buildId) {}

    public function handle(MobileBuildSigningConfiguration $signingConfiguration): void
    {
        $build = MobileAppBuild::query()->with('tenant')->findOrFail($this->buildId);
        $build->update(['status' => 'preparing', 'started_at' => now(), 'error' => null]);
        $workspace = storage_path("app/mobile-workspaces/tenant-{$build->tenant_id}/build-{$build->id}");

        try {
            if (!in_array($build->platform, ['android', 'ios'], true)) {
                throw new \RuntimeException('Unsupported mobile build platform.');
            }
            if (($build->platform === 'ios' && PHP_OS_FAMILY !== 'Darwin') || ($build->platform === 'android' && PHP_OS_FAMILY === 'Windows')) {
                throw new \RuntimeException($build->platform === 'ios'
                    ? 'iOS builds must run on a macOS worker with Xcode and CocoaPods.'
                    : 'Android builds must run on a Linux or macOS worker.');
            }
            if ($build->platform === 'android' && $build->build_type === 'release' && !$signingConfiguration->androidReleaseAvailable()) {
                throw new \RuntimeException('Android release signing configuration is unavailable on the build worker.');
            }
            if ($build->platform === 'ios' && !$signingConfiguration->iosReleaseAvailable()) {
                throw new \RuntimeException('iOS release signing configuration is unavailable on the build worker.');
            }

            $apiPath = base_path();
            $prepare = new Process([
                PHP_BINARY,
                $apiPath.'/artisan',
                'mobile:prepare',
                $build->tenant->slug,
                $build->platform,
                (string) $build->id,
            ], $apiPath, timeout: 6900);
            $prepare->run();
            if (!$prepare->isSuccessful()) {
                throw new \RuntimeException($this->processFailureSummary('Capacitor preparation', $prepare));
            }

            $build->update(['status' => 'building']);
            if ($build->platform === 'ios') {
                [$artifact, $relativePath] = $this->buildIosRelease($build, $workspace, $signingConfiguration->iosSigning());
            } else {
                if ($build->build_type === 'release') {
                    $gradle = new Process(['npx', 'cap', 'build', 'android'], $workspace, $this->signingEnvironment($build, $signingConfiguration), timeout: 6900);
                    $gradle->run();
                    if (!$gradle->isSuccessful()) {
                        throw new \RuntimeException($this->processFailureSummary('Android release build', $gradle));
                    }
                    $artifact = $workspace.'/android/app/build/outputs/bundle/release/app-release-signed.aab';
                    $relativePath = "mobile-builds/{$build->tenant_id}/{$build->id}/app-release.aab";
                } else {
                    $gradle = new Process(['./gradlew', 'assembleDebug'], $workspace.'/android', timeout: 6900);
                    $gradle->run();
                    if (!$gradle->isSuccessful()) {
                        throw new \RuntimeException($this->processFailureSummary('Android preview build', $gradle));
                    }
                    $artifact = $workspace.'/android/app/build/outputs/apk/debug/app-debug.apk';
                    $relativePath = "mobile-builds/{$build->tenant_id}/{$build->id}/app-debug.apk";
                }
            }

            if (!is_file($artifact)) {
                throw new \RuntimeException('Build succeeded but did not produce the expected signed artifact.');
            }

            $stream = fopen($artifact, 'rb');
            try {
                if (!Storage::disk(config('services.mobile.build_disk', 'local'))->put($relativePath, $stream, ['visibility' => 'private'])) {
                    throw new \RuntimeException('Could not store the generated mobile artifact.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $build->update([
                'status' => 'succeeded',
                'artifact_path' => $relativePath,
                'artifact_name' => basename($artifact),
                'artifact_size' => filesize($artifact),
                'finished_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $build->update([
                'status' => 'failed',
                'error' => 'Сборка не завершилась. Проверьте настройки build runner или обратитесь к администратору.',
                'finished_at' => now(),
            ]);
            report($exception);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function failed(Throwable $exception): void
    {
        $build = MobileAppBuild::query()->find($this->buildId);
        if ($build) {
            File::deleteDirectory(storage_path("app/mobile-workspaces/tenant-{$build->tenant_id}/build-{$build->id}"));
        }

        MobileAppBuild::query()->whereKey($this->buildId)->whereNotIn('status', ['succeeded', 'failed'])->update([
            'status' => 'failed',
            'error' => 'Сборка прервана. Проверьте состояние build worker или обратитесь к администратору.',
            'finished_at' => now(),
        ]);
    }

    private function signingEnvironment(MobileAppBuild $build, MobileBuildSigningConfiguration $signingConfiguration): array
    {
        $signing = $signingConfiguration->androidSigning();

        return [
            'CAPACITOR_APP_ID' => (string) $build->tenant->mobile_app_id,
            'CAPACITOR_APP_NAME' => (string) $build->tenant->mobile_app_name,
            'MOBILE_ANDROID_KEYSTORE_PATH' => (string) ($signing['keystore_path'] ?? ''),
            'MOBILE_ANDROID_KEYSTORE_PASSWORD' => (string) ($signing['keystore_password'] ?? ''),
            'MOBILE_ANDROID_KEY_ALIAS' => (string) ($signing['key_alias'] ?? ''),
            'MOBILE_ANDROID_KEY_PASSWORD' => (string) ($signing['key_password'] ?? ''),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function buildIosRelease(MobileAppBuild $build, string $workspace, array $signing): array
    {
        if ($build->build_type !== 'release') {
            throw new \RuntimeException('Only signed release IPA builds are supported for iOS.');
        }

        $iosPath = $workspace.'/ios';
        $archivePath = $workspace.'/build/App.xcarchive';
        $exportPath = $workspace.'/build/export';
        $exportOptionsPath = $workspace.'/build/ExportOptions.plist';
        File::ensureDirectoryExists(dirname($archivePath));
        File::ensureDirectoryExists($exportPath);

        $archive = new Process([
            'xcodebuild',
            '-workspace', $iosPath.'/App/App.xcworkspace',
            '-scheme', 'App',
            '-configuration', 'Release',
            '-destination', 'generic/platform=iOS',
            '-archivePath', $archivePath,
            'DEVELOPMENT_TEAM='.$signing['team_id'],
            'CODE_SIGN_STYLE=Manual',
            'CODE_SIGN_IDENTITY='.$signing['signing_identity'],
            'PROVISIONING_PROFILE_SPECIFIER='.str_replace('{bundle_id}', (string) $build->tenant->mobile_app_id, $signing['provisioning_profile_template']),
            'archive',
        ], $workspace, timeout: 6900);
        $archive->run();
        if (!$archive->isSuccessful()) {
            throw new \RuntimeException($this->processFailureSummary('iOS archive', $archive));
        }

        $bundleId = (string) $build->tenant->mobile_app_id;
        $profileSpecifier = str_replace('{bundle_id}', $bundleId, $signing['provisioning_profile_template']);
        $plist = <<<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>method</key><string>{$this->plistValue((string) ($signing['export_method'] ?? 'app-store-connect'))}</string>
<key>destination</key><string>export</string>
<key>signingStyle</key><string>manual</string>
<key>teamID</key><string>{$this->plistValue((string) $signing['team_id'])}</string>
<key>signingCertificate</key><string>{$this->plistValue((string) $signing['signing_identity'])}</string>
<key>provisioningProfiles</key><dict>
<key>{$this->plistValue($bundleId)}</key><string>{$this->plistValue($profileSpecifier)}</string>
</dict>
</dict></plist>
PLIST;
        File::put($exportOptionsPath, $plist);

        $export = new Process([
            'xcodebuild',
            '-exportArchive',
            '-archivePath', $archivePath,
            '-exportPath', $exportPath,
            '-exportOptionsPlist', $exportOptionsPath,
        ], $workspace, timeout: 6900);
        $export->run();
        if (!$export->isSuccessful()) {
            throw new \RuntimeException($this->processFailureSummary('iOS IPA export', $export));
        }

        $artifacts = glob($exportPath.'/*.ipa') ?: [];
        if (count($artifacts) !== 1) {
            throw new \RuntimeException('iOS export did not produce exactly one IPA artifact.');
        }

        return [$artifacts[0], "mobile-builds/{$build->tenant_id}/{$build->id}/app-release.ipa"];
    }

    private function plistValue(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function processFailureSummary(string $stage, Process $process): string
    {
        $exitCode = $process->getExitCode();

        return $stage.' failed'.($exitCode !== null ? ' with exit code '.$exitCode : '').'. Build output is omitted from application logs.';
    }
}
