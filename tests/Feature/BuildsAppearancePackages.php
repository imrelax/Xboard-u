<?php

namespace Tests\Feature;

use App\Services\AdminAppearance\AppearanceMount;
use Illuminate\Support\Facades\File;
use ZipArchive;

trait BuildsAppearancePackages
{
    private string $appearanceTemp;
    private string $originalStorage;

    protected function isolateStorage(): void
    {
        $this->appearanceTemp = realpath(sys_get_temp_dir()) . '/xb-theme-' . bin2hex(random_bytes(10));
        mkdir($this->appearanceTemp . '/theme', 0750, true);
        $this->originalStorage = storage_path();
        $this->app->useStoragePath($this->appearanceTemp);
        $this->app->instance(AppearanceMount::class, new class extends AppearanceMount {
            public string $mount = 'fixture';

            public function identity(string $base): ?string
            {
                return $this->mount ?: null;
            }
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->originalStorage)) {
            $this->app->useStoragePath($this->originalStorage);
            File::deleteDirectory($this->appearanceTemp);
        }
        parent::tearDown();
    }

    protected function metadata(string $id = 'aurora', string $version = '1.0.0'): string
    {
        return json_encode(['schema' => 2, 'type' => 'admin-appearance', 'id' => $id,
            'name' => '极光', 'version' => $version], JSON_THROW_ON_ERROR);
    }

    protected function picture(string $format = 'png'): string
    {
        $image = imagecreatetruecolor(32, 18);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 51, 119, 170, 127));
        ob_start();
        ('image' . $format)($image);
        return ob_get_clean();
    }

    protected function zip(array $files, string $prefix = ''): string
    {
        $path = $this->appearanceTemp . '/' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        if ($prefix !== '') {
            $zip->addEmptyDir($prefix);
        }
        foreach ($files as $name => $bytes) {
            if (str_ends_with($name, '/') && $bytes === '') {
                $zip->addEmptyDir($prefix . $name);
            } else {
                $zip->addFromString($prefix . $name, $bytes);
            }
        }
        $zip->close();
        return $path;
    }
}
