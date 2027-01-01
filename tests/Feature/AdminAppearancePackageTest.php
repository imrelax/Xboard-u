<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\AdminAppearance\AppearanceLibrary;
use App\Services\AdminAppearance\AppearanceCss;
use App\Services\AdminAppearance\AppearanceMount;
use App\Services\AdminAppearance\AppearancePackage;
use App\Services\AdminAppearance\AppearanceStorage;
use App\Services\AdminAppearance\PackageConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAppearancePackageTest extends TestCase
{
    use RefreshDatabase, BuildsAppearancePackages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateStorage();
    }

    private function reject(callable $operation, int $status = 422): void
    {
        try {
            $operation();
            self::fail('Expected rejection');
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getCode());
        }
    }

    public function test_config_distinguishes_duplicate_keys_and_preserves_valid_metadata(): void
    {
        $valid = $this->metadata();
        $this->assertSame('极光', PackageConfig::parse($valid)['name']);
        foreach (['"name":"test"', '"\u0069d":"abc"', '"light":{"ring":"#233445","ring":"#444444"}',
            '"script":true', '"light":[]'] as $extra) {
            $this->reject(fn () => PackageConfig::parse(substr($valid, 0, -1) . ',' . $extra . '}'));
        }
        foreach (['1.1', 'v1.2.3', '1.02.3', '1.10.0-beta'] as $version) {
            $this->reject(fn () => PackageConfig::parse($this->metadata('test', $version)));
        }
    }

    private function prepare(array $files, array $assets = [], string $prefix = ''): array
    {
        $storage = app(AppearanceStorage::class);
        $disk = $storage->inspect([]);
        $stage = null;
        foreach ($assets as $i => $asset) {
            $part = ['shell', 'login', 'error'][$i];
            $files['style.css'] .= '[data-xb="' . $part . '"]{background-image:url("' . $asset . '")}';
        }
        [$ref, $manifest] = app(AppearancePackage::class)->prepare(
            $this->zip($files, $prefix),
            [new AppearanceCss(), 'compile'],
            function () use ($disk, $storage, &$stage) {
                return $stage = $storage->begin($disk, []);
            }
        );
        return [$ref, $manifest, $stage];
    }

    public function test_one_root_images_reencoded_public_lookup_and_retirement(): void
    {
        $storage = app(AppearanceStorage::class);
        $this->assertSame('ready', $storage->inspect([])->state);
        $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
        $files = ['config.json' => $this->metadata(), 'style.css' => '[data-xb="card"]{color:#000000}',
            'assets/a.png' => $this->picture(), 'assets/b.jpg' => $this->picture('jpeg'),
            'assets/c.webp' => $this->picture('webp')];
        [$ref, $manifest, $stage] = $this->prepare($files, ['assets/a.png', 'assets/b.jpg', 'assets/c.webp'], '极光/');
        $this->assertCount(3, $manifest['images']);
        $this->assertFileDoesNotExist($stage['path'] . '/preview.webp');
        $url = '/_xb/appearance/' . $ref->revision . '/';
        $this->get($url . '00')->assertNotFound();
        $storage->publish($storage->inspect([]), $stage);
        $this->get($url . '00')->assertNotFound();
        DB::table('v2_settings')->insert(['name' => AppearanceLibrary::KEY,
            'value' => json_encode(['active' => 'default', 'themes' => [$ref->id => $ref]])]);
        $this->get($url . 'preview')->assertNotFound();
        foreach (['00', '01', '02'] as $asset) {
            $response = $this->get($url . $asset)->assertOk()->assertHeader('Content-Type', 'image/webp')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('immutable', $response->headers->get('Cache-Control'));
            $this->assertSame($manifest['images'][$asset]['sha256'], hash('sha256', $response->getContent()));
            if ($asset === '00') {
                $this->assertSame(127, imagecolorat(imagecreatefromstring($response->getContent()), 0, 0) >> 24);
            }
        }
        $this->get($url . '09')->assertNotFound();
        $this->get($url . 'manifest.json')->assertNotFound();
        $this->get('/_xb/appearance/bad/00')->assertNotFound();
        $dir = storage_path('theme/.admin-appearances/releases/' . $ref->revision);
        $file = $dir . '/00.webp';
        $image = file_get_contents($file);
        $image[40] = chr(ord($image[40]) ^ 1);
        file_put_contents($file, $image);
        $this->assertStringContainsString('no-store', $this->get($url . '00')->assertNotFound()->headers->get('Cache-Control'));
        DB::table('v2_settings')->where('name', AppearanceLibrary::KEY)->delete();
        $this->get($url . 'preview')->assertNotFound();
        $storage->cleanup($stage['root'], $ref->revision);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_rejects_mixed_packages_and_unsupported_images(): void
    {
        $files = ['config.json' => $this->metadata(), 'style.css' => '[data-xb="card"]{color:#112233}'];
        foreach (['.DS_Store', 'preview.webp', 'second/config.json', 'assets/unused.png', 'assets/extra.svg', 'dashboard.blade.php'] as $name) {
            $this->reject(fn () => $this->prepare($files + [$name => 'invalid']));
        }
        $this->reject(fn () => $this->prepare($files, ['assets/missing.png']));
        $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
        $png = $this->picture();
        $webp = $this->picture('webp');
        $animation = substr($png, 0, 33) . pack('N', 8) . 'acTL' . str_repeat("\0", 12) . substr($png, 33);
        $webp[20] = chr(ord($webp[20]) | 2);
        foreach (['a.png' => $animation, 'b.jpg' => $png, 'c.webp' => $webp, 'd.png' => substr($png, 0, -12)] as $name => $bad) {
            $this->reject(fn () => $this->prepare($files + ['assets/' . $name => $bad], ['assets/' . $name]));
        }
    }

    public function test_package_quotas_reject_oversized_members_before_staging(): void
    {
        $base = ['config.json' => $this->metadata(), 'style.css' => '[data-xb="card"]{border-radius:12px}'];
        foreach ([
            ['style.css' => $base['style.css'] . str_repeat(' ', 65536)],
            ['config.json' => $base['config.json'] . str_repeat(' ', 16384)],
            ['motion.css' => str_repeat('x', 262145)],
            array_fill_keys(array_map(fn ($n) => "assets/$n.png", range(1, 23)), 'x'),
        ] as $files) {
            $this->reject(fn () => $this->prepare($files + $base));
            $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
        }
    }

    public function test_missing_mount_and_missing_releases_are_not_recreated(): void
    {
        $storage = app(AppearanceStorage::class);
        $mount = app(AppearanceMount::class);
        $ref = (object) ['schema' => 2, 'id' => 'aurora', 'version' => '1.0.0', 'revision' => str_repeat('a', 32),
            'manifest_sha256' => str_repeat('b', 64)];
        $this->assertSame('unavailable', $storage->inspect(['aurora' => $ref])->state);
        $disk = $storage->inspect([]);
        $mount->mount = '';
        $this->assertSame('unavailable', $storage->inspect([])->state);
        $this->reject(fn () => $storage->begin($disk, []), 409);
        $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
        $mount->mount = 'fixture';
        $stage = $storage->begin($disk, []);
        $mount->mount = 'replacement';
        $this->reject(fn () => $storage->publish($storage->inspect([]), $stage), 409);
        $this->assertDirectoryExists($stage['path']);
    }
}
