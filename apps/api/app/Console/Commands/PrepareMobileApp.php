<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Mobile\MobileAppConfiguration;
use App\Services\Mobile\MobileAppIconGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class PrepareMobileApp extends Command
{
    protected $signature = 'mobile:prepare {tenantSlug} {platform=android} {buildId?}';
    protected $description = 'Generate an isolated company storefront bundle and prepare its Capacitor platform';

    public function handle(MobileAppConfiguration $mobileConfig, MobileAppIconGenerator $iconGenerator): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('tenantSlug'))->where('is_active', true)->first();
        if (!$tenant) {
            $this->error('Компания не найдена или отключена.');
            return self::FAILURE;
        }

        $platform = strtolower((string) $this->argument('platform'));
        if (!in_array($platform, ['android', 'ios'], true)) {
            $this->error('Платформа должна быть android или ios.');
            return self::FAILURE;
        }
        if ($platform === 'ios' && PHP_OS_FAMILY !== 'Darwin') {
            $this->error('Для подготовки iOS-проекта нужен macOS с Xcode и CocoaPods.');
            return self::FAILURE;
        }
        if (!$tenant->mobile_app_id || !$tenant->mobile_app_name) {
            $this->error('Заполните имя приложения и bundle ID в настройках компании.');
            return self::FAILURE;
        }

        $buildId = $this->argument('buildId');
        if ($buildId !== null && !ctype_digit((string) $buildId)) {
            $this->error('ID сборки должен быть числом.');
            return self::FAILURE;
        }

        $apiBase = $mobileConfig->apiBaseFor($tenant);
        if (!$apiBase) {
            $this->error('Проверьте custom domain компании или настройте MOBILE_PUBLIC_API_BASE с публичным HTTPS API URL на сервере.');
            return self::FAILURE;
        }

        $sourcePath = realpath(base_path('../web'));
        if (!$sourcePath || !is_file($sourcePath.'/package.json')) {
            $this->error('Не найдена директория apps/web.');
            return self::FAILURE;
        }

        $workspaceName = $buildId === null ? 'manual' : 'build-'.$buildId;
        $workspacePath = storage_path('app/mobile-workspaces/tenant-'.$tenant->id.'/'.$workspaceName);
        File::ensureDirectoryExists($workspacePath);
        foreach (['app', 'server', 'public'] as $directory) {
            $source = $sourcePath.'/'.$directory;
            $target = $workspacePath.'/'.$directory;
            if (is_dir($source)) {
                File::deleteDirectory($target);
                File::copyDirectory($source, $target);
            }
        }
        foreach (['package.json', 'package-lock.json', 'nuxt.config.ts', 'capacitor.config.ts'] as $file) {
            if (!File::copy($sourcePath.'/'.$file, $workspacePath.'/'.$file)) {
                $this->error("Не удалось скопировать {$file} в рабочую папку компании.");
                return self::FAILURE;
            }
        }

        $modulesLink = $workspacePath.'/node_modules';
        if (!file_exists($modulesLink) && !is_link($modulesLink) && !symlink($sourcePath.'/node_modules', $modulesLink)) {
            $this->error('Не удалось подключить установленный node_modules.');
            return self::FAILURE;
        }

        $node = new Process(['node', '--version'], $workspacePath);
        $node->run();
        if (!$node->isSuccessful() || !preg_match('/v(\d+)/', trim($node->getOutput()), $version) || (int) $version[1] < 22) {
            $this->error('Для генерации Nuxt требуется Node.js 22 или новее в PATH процесса php artisan.');
            return self::FAILURE;
        }

        $environment = [
            'NUXT_PUBLIC_API_BASE' => rtrim($apiBase, '/'),
            'NUXT_PUBLIC_TENANT_SLUG' => $tenant->slug,
            'CAPACITOR_APP_ID' => $tenant->mobile_app_id,
            'CAPACITOR_APP_NAME' => $tenant->mobile_app_name,
        ];

        if (!$this->runProcess(['npm', 'run', 'generate'], $workspacePath, $environment, 'Генерирую web bundle')) {
            return self::FAILURE;
        }

        $platformPath = $workspacePath.'/'.$platform;
        if (!is_dir($platformPath) && !$this->runProcess(['npx', 'cap', 'add', $platform], $workspacePath, $environment, 'Создаю native-проект')) {
            return self::FAILURE;
        }
        if (!$this->runProcess(['npx', 'cap', 'sync', $platform], $workspacePath, $environment, 'Синхронизирую Capacitor')) {
            return self::FAILURE;
        }

        if ($platform === 'android') {
            $iconGenerator->generateAndroid($tenant, $platformPath.'/app/src/main/res');
        } else {
            $iconGenerator->generateIos($tenant, $platformPath.'/App/App/Assets.xcassets/AppIcon.appiconset');
        }

        $this->info("Подготовлен {$platform} проект для {$tenant->name} ({$tenant->mobile_app_id}): {$workspacePath}");
        return self::SUCCESS;
    }

    private function runProcess(array $command, string $path, array $environment, string $label): bool
    {
        $this->line($label.': '.implode(' ', $command));
        $process = new Process($command, $path, $environment, timeout: null);
        $process->run(fn (string $type, string $buffer) => $this->output->write($buffer));
        if ($process->isSuccessful()) {
            return true;
        }

        $this->error("Команда завершилась с кодом {$process->getExitCode()}.");
        return false;
    }
}

