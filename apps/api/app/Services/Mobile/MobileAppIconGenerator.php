<?php

namespace App\Services\Mobile;

use App\Models\Tenant;
use Illuminate\Support\Facades\File;
use RuntimeException;

class MobileAppIconGenerator
{
    private const DENSITIES = [
        'mdpi' => 48,
        'hdpi' => 72,
        'xhdpi' => 96,
        'xxhdpi' => 144,
        'xxxhdpi' => 192,
    ];

    public function generateAndroid(Tenant $tenant, string $resourcePath): void
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Для генерации фирменной Android-иконки установите PHP GD на build worker.');
        }

        $primary = $this->parseColor($tenant->primary_color ?: '#fff0df');
        $accent = $this->parseColor($tenant->accent_color ?: '#f08300');
        $fullIcon = $this->drawIcon(1024, $primary, $accent, false);
        $foreground = $this->drawIcon(1024, $primary, $accent, true);

        try {
            foreach (self::DENSITIES as $density => $size) {
                $directory = $resourcePath.'/mipmap-'.$density;
                File::ensureDirectoryExists($directory);
                $this->saveResized($fullIcon, $directory.'/ic_launcher.png', $size);
                $this->saveResized($fullIcon, $directory.'/ic_launcher_round.png', $size);
                $this->saveResized($foreground, $directory.'/ic_launcher_foreground.png', $size);
            }

            $adaptivePath = $resourcePath.'/mipmap-anydpi-v26';
            File::ensureDirectoryExists($adaptivePath);
            $adaptiveIcon = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@color/mobile_app_icon_background" />
    <foreground android:drawable="@mipmap/ic_launcher_foreground" />
</adaptive-icon>
XML;
            $this->putFile($adaptivePath.'/ic_launcher.xml', $adaptiveIcon);
            $this->putFile($adaptivePath.'/ic_launcher_round.xml', $adaptiveIcon);

            $valuesPath = $resourcePath.'/values';
            File::ensureDirectoryExists($valuesPath);
            $this->putFile($valuesPath.'/mobile_app_icon.xml', sprintf(
                "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n    <color name=\"mobile_app_icon_background\">%s</color>\n</resources>\n",
                $tenant->primary_color ?: '#fff0df',
            ));
        } finally {
            imagedestroy($fullIcon);
            imagedestroy($foreground);
        }
    }

    public function generateIos(Tenant $tenant, string $appIconSetPath): void
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Для генерации фирменной iOS-иконки установите PHP GD на build worker.');
        }

        $contentsPath = $appIconSetPath.'/Contents.json';
        if (!File::exists($contentsPath)) {
            throw new RuntimeException('Не найден AppIcon.appiconset/Contents.json в подготовленном iOS-проекте.');
        }

        $contents = json_decode(File::get($contentsPath), true);
        $filename = collect($contents['images'] ?? [])->first(fn (array $image): bool => ($image['size'] ?? null) === '1024x1024')['filename'] ?? null;
        if (!is_string($filename) || $filename === '') {
            throw new RuntimeException('В iOS AppIcon.appiconset не объявлена универсальная иконка 1024x1024.');
        }

        $icon = $this->drawIcon(
            1024,
            $this->parseColor($tenant->primary_color ?: '#fff0df'),
            $this->parseColor($tenant->accent_color ?: '#f08300'),
            false,
        );
        try {
            if (!imagepng($icon, $appIconSetPath.'/'.$filename)) {
                throw new RuntimeException('Не удалось сохранить фирменную iOS-иконку.');
            }
        } finally {
            imagedestroy($icon);
        }
    }

    private function drawIcon(int $size, array $primary, array $accent, bool $transparentBackground): \GdImage
    {
        $image = imagecreatetruecolor($size, $size);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        imagealphablending($image, true);

        if (!$transparentBackground) {
            $background = imagecolorallocate($image, ...$primary);
            imagefilledrectangle($image, 0, 0, $size, $size, $background);
        }

        $plate = imagecolorallocate($image, 255, 255, 250);
        $inner = imagecolorallocate($image, ...$primary);
        $food = imagecolorallocate($image, ...$accent);
        $white = imagecolorallocate($image, 255, 255, 255);

        imagefilledellipse($image, 512, 512, 650, 650, $plate);
        imagefilledellipse($image, 512, 512, 520, 520, $inner);
        imagefilledellipse($image, 512, 512, 390, 390, $food);
        imagefilledellipse($image, 420, 455, 92, 92, $white);
        imagefilledellipse($image, 590, 435, 78, 78, $white);
        imagefilledellipse($image, 535, 585, 88, 88, $white);

        return $image;
    }

    private function saveResized(\GdImage $source, string $path, int $size): void
    {
        $target = imagecreatetruecolor($size, $size);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $size, $size, imagesx($source), imagesy($source));
        try {
            if (!imagepng($target, $path)) {
                throw new RuntimeException("Не удалось сохранить Android-иконку: {$path}");
            }
        } finally {
            imagedestroy($target);
        }
    }

    private function putFile(string $path, string $contents): void
    {
        if (File::put($path, $contents) === false) {
            throw new RuntimeException("Не удалось сохранить Android resource: {$path}");
        }
    }

    private function parseColor(string $value): array
    {
        if (!preg_match('/^#([0-9a-f]{6})$/i', $value, $matches)) {
            throw new RuntimeException('Фирменные цвета компании должны быть в формате #RRGGBB.');
        }

        return [
            hexdec(substr($matches[1], 0, 2)),
            hexdec(substr($matches[1], 2, 2)),
            hexdec(substr($matches[1], 4, 2)),
        ];
    }
}
