<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\Plugin\PluginManager;
use App\Services\ThemeService;
use App\Support\PackageFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class PackageManagementTest extends TestCase
{
    use RefreshDatabase;

    private function archive(array $members): UploadedFile
    {
        $file = tmpfile();
        $zip = new ZipArchive();
        $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($members as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return UploadedFile::fake()->createWithContent('Theme.zip', file_get_contents(stream_get_meta_data($file)['uri']));
    }

    public function test_theme_upgrade_rejects_invalid_candidate_and_publishes_static_files_only(): void
    {
        $name = 'Example' . Str::random(10);
        $theme = app(ThemeService::class);
        $installed = storage_path('theme/' . $name);
        $public = public_path('theme/' . $name);
        $members = [
            'config.json' => json_encode(['name' => $name, 'version' => '1.0.0']),
            'dashboard.blade.php' => 'template', 'assets/main.css' => 'one',
        ];
        try {
            $this->assertTrue($theme->upload($this->archive($members)));
            $theme->publish($name);
            $this->assertSame('one', file_get_contents($public . '/assets/main.css'));
            $this->assertFileDoesNotExist($public . '/dashboard.blade.php');
            $this->assertFileDoesNotExist($public . '/config.json');
            try {
                $theme->upload($this->archive($members + ['assets/invalid?.txt' => 'invalid']));
                $this->fail('Invalid candidate should be rejected.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Invalid package member name', $e->getMessage());
            }
            $this->assertSame('one', file_get_contents($installed . '/assets/main.css'));
            $members['config.json'] = json_encode(['name' => $name, 'version' => '1.0.1']);
            $members['assets/main.css'] = 'two';
            $file = $this->archive($members);
            $review = $theme->upload($file);
            $this->assertTrue($review['requires_confirmation']);
            $this->assertFalse($review['active']);
            $this->assertSame('one', file_get_contents($installed . '/assets/main.css'));
            $this->assertTrue($theme->upload($file, $review['confirmation']));
            $this->assertSame('two', file_get_contents($installed . '/assets/main.css'));
            $this->assertTrue($theme->delete($name));
            $this->assertDirectoryDoesNotExist($installed);
        } finally {
            File::deleteDirectory($public);
            File::deleteDirectory($installed);
        }
    }

    public function test_active_user_theme_upgrade_keeps_custom_values_and_refreshes_static_files(): void
    {
        $name = 'Custom' . Str::random(10);
        $theme = app(ThemeService::class);
        $package = function (string $version) use ($name) {
            $configs = [['field_name' => 'color', 'default_value' => 'black']];
            if ($version !== '1.0.0') {
                $configs[] = ['field_name' => 'accent', 'default_value' => 'blue'];
            }
            return $this->archive([
                'config.json' => json_encode(compact('name', 'version', 'configs')),
                'dashboard.blade.php' => 'Dashboard ' . $version,
                'assets/main.css' => '/* ' . $version . ' */',
            ]);
        };
        $asset = public_path("theme/$name/assets/main.css");
        try {
            $this->assertTrue($theme->upload($package('1.0.0')));
            $theme->switch($name);
            $theme->updateConfig($name, ['color' => 'pink']);
            $this->get('/')->assertSee('Dashboard 1.0.0');
            $next = $package('1.0.1');
            $review = $theme->upload($next);
            $this->assertSame([$name, '1.0.0', '1.0.1', true], [
                $review['name'], $review['from'], $review['to'], $review['active'],
            ]);
            $this->assertSame('/* 1.0.0 */', file_get_contents($asset));
            $this->assertTrue($theme->upload($next, $review['confirmation']));
            $this->assertSame($name, ThemeService::activeTheme());
            $this->assertSame(['color' => 'pink', 'accent' => 'blue'], $theme->getConfig($name));
            $this->assertSame('/* 1.0.1 */', file_get_contents($asset));
            $this->assertFileDoesNotExist(public_path("theme/$name/config.json"));
            $this->get('/')->assertSee('Dashboard 1.0.1');

            $later = $package('1.0.2');
            $token = $theme->upload($later)['confirmation'];
            $theme->switch('Xboard');
            foreach ([[$next, null], [$package('1.0.0'), null], [$later, $token]] as [$file, $confirmation]) {
                try {
                    $theme->upload($file, $confirmation);
                    $this->fail('Equal, lower, or stale upgrades must be refused.');
                } catch (ApiException $error) {
                    $this->assertSame(409, $error->getCode());
                }
            }
            $theme->delete($name);
            $this->expectException(ApiException::class);
            $this->expectExceptionCode(409);
            $theme->upload($later, $token);
        } finally {
            File::deleteDirectory(public_path("theme/$name"));
            File::deleteDirectory(storage_path("theme/$name"));
        }
    }

    public function test_user_theme_updates_require_the_original_case_and_the_reviewed_file(): void
    {
        $name = 'Example' . Str::random(10);
        $theme = app(ThemeService::class);
        $make = fn ($name, $version, $view = 'theme') => $this->archive([
            'config.json' => json_encode(['name' => $name, 'version' => $version, 'configs' => [
                ['field_name' => 'color', 'default_value' => 'blue'],
            ]]),
            'dashboard.blade.php' => $view,
        ]);
        try {
            $theme->upload($make($name, '1.0.0'));
            $theme->updateConfig($name, ['color' => 'red']);
            $next = $make($name, '1.1.0');
            $review = $theme->upload($next);
            foreach ([[$make(strtolower($name), '1.1.0'), null],
                [$make($name, '1.1.0', 'different'), $review['confirmation']]] as [$file, $token]) {
                try {
                    $theme->upload($file, $token);
                    $this->fail('Unreviewed update should not modify the existing theme');
                } catch (ApiException $error) {
                    $this->assertSame(409, $error->getCode());
                }
            }
            $this->assertSame('red', $theme->getConfig($name)['color']);
            $this->assertSame('1.0.0', $theme->getList()[$name]['version']);
            $this->assertTrue($theme->upload($next, $review['confirmation']));
            $this->assertSame('red', $theme->getConfig($name)['color']);
        } finally {
            File::deleteDirectory(storage_path("theme/$name"));
            File::deleteDirectory(storage_path('theme/' . strtolower($name)));
        }
    }

    public function test_setting_write_failure_keeps_the_active_user_package_and_public_assets(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite local rollback fixture');
        }
        $name = 'Rollback' . Str::random(10);
        $theme = app(ThemeService::class);
        $make = fn ($version) => $this->archive([
            'config.json' => json_encode(['name' => $name, 'version' => $version,
                'configs' => [['field_name' => $version === '1.0.0' ? 'first' : 'extra', 'default_value' => $version]]]),
            'dashboard.blade.php' => $version,
            'asset.css' => $version,
        ]);
        try {
            $theme->upload($make('1.0.0'));
            $theme->switch($name);
            $candidate = $make('1.0.1');
            $review = $theme->upload($candidate);
            DB::statement("CREATE TRIGGER fail_theme_setting BEFORE UPDATE OF value ON v2_settings
                WHEN OLD.name = 'theme_" . strtolower($name) . "' BEGIN SELECT RAISE(ABORT, 'test rollback'); END");
            try {
                $theme->upload($candidate, $review['confirmation']);
                $this->fail('Expected a settings error');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertStringContainsString('test rollback', $error->getMessage());
            } finally {
                DB::statement('DROP TRIGGER fail_theme_setting');
            }
            $this->assertSame('1.0.0', file_get_contents(storage_path("theme/$name/dashboard.blade.php")));
            $this->assertSame('1.0.0', file_get_contents(public_path("theme/$name/asset.css")));
            $this->assertSame(['first' => '1.0.0'], $theme->getConfig($name));
            $this->assertSame($name, ThemeService::activeTheme());
        } finally {
            File::deleteDirectory(public_path("theme/$name"));
            File::deleteDirectory(storage_path("theme/$name"));
        }
    }

    public function test_active_theme_selection_and_dotted_directory_match_the_public_route(): void
    {
        $name = 'Example.' . Str::random(10);
        $theme = app(ThemeService::class);
        try {
            $this->assertTrue($theme->upload($this->archive([
                'config.json' => json_encode(['name' => $name, 'version' => '1.0.0']),
                'dashboard.blade.php' => 'Theme fixture {{ $theme }}',
            ])));
            foreach ([[null, $name], [$name, null], [$name, 'Xboard']] as [$current, $legacy]) {
                admin_setting(['frontend_theme' => $current, 'current_theme' => $legacy]);
                $this->assertSame($name, ThemeService::activeTheme());
                $this->get('/')->assertOk()->assertSee('Theme fixture ' . $name);
                $this->assertTrue($theme->refreshCurrentTheme());
                try {
                    $theme->delete($name);
                    $this->fail('Active theme deletion should be rejected');
                } catch (\Exception $e) {
                    $this->assertSame('Current theme cannot be deleted', $e->getMessage());
                }
            }
            try {
                $theme->switch('missing-' . $name);
                $this->fail('Unknown theme should be rejected');
            } catch (\Exception $e) {
                $this->assertSame('Theme not found', $e->getMessage());
            }
            $this->assertSame($name, ThemeService::activeTheme());
            $this->assertTrue($theme->switch('Xboard'));
            $this->assertSame('Xboard', admin_setting('current_theme'));
            $this->assertSame('Xboard', admin_setting('frontend_theme'));
            $this->assertTrue($theme->delete($name));
        } finally {
            File::deleteDirectory(public_path('theme/' . $name));
            File::deleteDirectory(storage_path('theme/' . $name));
        }
    }

    public function test_plugin_upload_update_uninstall_and_protected_directory(): void
    {
        $code = 'fixture_' . strtolower(Str::random(10));
        $manager = app(PluginManager::class);
        $path = $manager->getUserPluginPath($code);
        $manifest = ['name' => 'Fixture', 'code' => $code, 'version' => '1.0.0', 'author' => 'Tests', 'description' => 'Test package'];
        try {
            foreach (['1.0.0', '1.1.0'] as $version) {
                $manifest['version'] = $version;
                $this->assertTrue($manager->upload($this->archive(['Package/config.json' => json_encode($manifest)])));
                $this->assertSame($version, json_decode(file_get_contents($path . '/config.json'), true)['version']);
            }
            $manifest['version'] = '1.1.1';
            \Laravel\Sanctum\Sanctum::actingAs(new \App\Models\User(['is_admin' => true]));
            $url = '/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/upload';
            $members = ['UnrelatedDirectory/config.json' => json_encode($manifest)];
            $this->post($url, ['file' => $this->archive($members)])
                ->assertOk()->assertExactJson(['message' => '插件上传成功', 'data' => ['code' => $code]]);
            $this->post($url, ['file' => $this->archive($members)])
                ->assertStatus(400)->assertJsonMissingPath('data.code');

            $this->assertTrue($manager->delete($code));
            $this->assertDirectoryDoesNotExist($path);
            $this->assertTrue($manager->isCorePlugin('telegram'));
            $this->expectException(\Exception::class);
            $manager->delete('telegram');
        } finally {
            File::deleteDirectory($path);
        }
    }
}
