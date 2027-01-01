<?php

namespace Tests\Feature\Admin;

use App\Services\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class ThemeAssetUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrading_the_active_theme_publishes_assets_before_returning(): void
    {
        $name = 'audit-theme-'.Str::lower(Str::random(10));
        $path = tempnam(sys_get_temp_dir(), 'xboard-theme-');
        $themes = app(ThemeService::class);
        try {
            foreach (['1.0.0', '2.0.0'] as $version) {
                $zip = new ZipArchive();
                $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
                $zip->addFromString('config.json', json_encode(['name' => $name, 'version' => $version]));
                $zip->addFromString('dashboard.blade.php', '<p>Fixture theme</p>');
                $zip->addFromString('fixture.css', "/* $version */");
                $zip->close();

                $file = new UploadedFile($path, 'fixture.zip', 'application/zip', null, true);
                if ($version === '1.0.0') {
                    $this->assertTrue($themes->upload($file));
                    $this->assertTrue($themes->switch($name));
                } else {
                    $review = $themes->upload($file);
                    $this->assertTrue($review['requires_confirmation']);
                    $this->assertSame('/* 1.0.0 */', File::get(public_path("theme/$name/fixture.css")));
                    $this->assertTrue($themes->upload($file, $review['confirmation']));
                }
                $this->assertSame("/* $version */", File::get(public_path("theme/$name/fixture.css")));
                $this->assertFileDoesNotExist(public_path("theme/$name/dashboard.blade.php"));
            }
        } finally {
            File::delete($path);
            File::deleteDirectory(public_path("theme/$name"));
            File::deleteDirectory(storage_path("theme/$name"));
        }
    }
}
