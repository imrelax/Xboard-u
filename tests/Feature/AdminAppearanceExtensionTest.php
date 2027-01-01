<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\AdminAppearance\AppearanceExtension;
use App\Services\AdminAppearance\AppearanceLibrary;
use App\Services\AdminAppearance\AppearanceStorage;
use App\Services\AdminAppearanceService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAppearanceExtensionTest extends TestCase
{
    use RefreshDatabase, BuildsAppearancePackages;

    private const CSS = '[data-xb="card"]{border-radius:16px}';
    private const SCRIPT = 'import "./lib/glow.js"; document.body.dataset.demo = "ready";';
    private const MOTION = '@keyframes demo { from {opacity:.4} to {opacity:1} }';
    private AdminAppearanceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateStorage();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        $this->service = app(AdminAppearanceService::class);
    }

    private function target(string $id): array
    {
        $card = collect($this->service->listing()['themes'])->firstWhere('id', $id);
        return [$id, $card['revision'] ?? null, $card['expected']];
    }

    private function package(array $files, string $id = 'lumen', string $version = '1.0.0', string $prefix = ''): string
    {
        return $this->zip($files + [
            'config.json' => $this->metadata($id, $version),
            'style.css' => self::CSS,
        ], $prefix);
    }

    private function reject(callable $work, int $status = 422): void
    {
        try {
            $work();
            self::fail('Expected rejection');
        } catch (ApiException $e) {
            self::assertSame($status, $e->getCode(), $e->getMessage());
        }
    }

    private function directory(string $revision): string
    {
        return storage_path('theme/.admin-appearances/releases/' . $revision);
    }

    public function test_only_declared_text_files_are_staged_in_both_directory_layouts(): void
    {
        $js = ['theme.js' => 'document.body.dataset.loaded = "yes";'];
        $css = ['motion.css' => self::MOTION];
        foreach (['', 'Lumen/'] as $prefix) {
            foreach (['none' => [], 'js' => $js, 'css' => $css, 'both' => $css + $js] as $type => $files) {
                $this->service->uploadZip($this->package($files, 'lumen', '1.0.0', $prefix));
                $ref = AppearanceLibrary::read()['themes']['lumen'];
                self::assertCount(5, (array) $ref);
                $dir = $this->directory($ref->revision);
                $manifest = app(AppearanceStorage::class)->manifest($dir, $ref);
                self::assertSame(hash_file('sha256', "$dir/manifest.json"), $ref->manifest_sha256);
                self::assertCount(6, $manifest);
                self::assertSame(2, $manifest['format']);
                self::assertSame($type, AppearanceExtension::type($manifest['extension']['files']));
                self::assertSame([], $manifest['images']);
                self::assertSame(0, $manifest['extension']['base_image_count']);
                self::assertCount(1 + count($files), glob("$dir/*"));
                $this->service->delete(...$this->target('lumen'));
                self::assertDirectoryDoesNotExist($dir);
            }
        }
    }

    public function test_invalid_members_fail_before_a_review_or_staging(): void
    {
        $this->service->uploadZip($this->package([]));
        $snapshot = $this->target('lumen');
        $root = storage_path('theme/.admin-appearances');
        foreach ([
            ['lib/mod.js' => 'demo'], ['lib/' => ''], ['theme.js' => '1', 'lib/bad/a.js' => 'demo'],
            ['theme.js' => "  \n"], ['theme.js' => "\xef\xbb\xbf"], ['motion.css' => "\xFF"],
            ['theme.js' => "abc\0x"], ['motion.css' => 'a', 'Theme.js' => 'demo'],
            ['theme.js' => 'x', 'THEME.JS' => 'x'], ['script.js' => 'x'], ['unknown/' => ''],
            ['lib/config.json' => '{}'], ['preview.webp' => $this->picture('webp')],
            ['style.css' => self::MOTION, 'motion.css' => self::MOTION],
            ['theme.js' => 'x', 'lib/u.js' => str_repeat(' ', 4194304)],
            ['theme.js' => 'x'] + array_fill_keys(array_map(fn ($n) => "lib/m$n.js", range(1, 9)), 'x'),
            ['theme.js' => 'x'] + array_fill_keys(array_map(fn ($n) => "assets/i$n.jpg", range(1, 14)), 'x'),
            ['config.json' => json_encode(json_decode($this->metadata(), true) + ['effects' => ['overlay' => ['type' => 'snow']]]),
                'theme.js' => 'x'],
        ] as $entries) {
            $this->reject(fn () => $this->service->uploadZip($this->package($entries, 'lumen', '1.1.0')));
        }
        self::assertSame($snapshot, $this->target('lumen'));
        self::assertSame([], glob("$root/staging/*"));
        self::assertCount(1, glob("$root/releases/*"));
    }

    public function test_logical_names_only_serve_the_checked_active_revision_and_current_bytes(): void
    {
        $meta = json_decode($this->metadata('lumen'), true);
        $meta['effects'] = ['interactions' => ['page' => 'fade']];
        $package = $this->package([
            'config.json' => json_encode($meta),
            'style.css' => '[data-xb="shell"]{background-image:url("assets/z.png")}',
            'theme.js' => "\xef\xbb\xbf" . self::SCRIPT,
            'lib/' => '', 'assets/' => '', 'lib/glow.js' => 'export const glow = 1;',
            'motion.css' => self::MOTION, 'assets/z.png' => $this->picture(),
            'assets/b.jpg' => $this->picture('jpeg'), 'assets/a.png' => $this->picture(),
        ], prefix: 'Lumen/');
        $this->service->uploadZip($package);
        $target = $this->target('lumen');
        $revision = $target[1];
        $dir = $this->directory($revision);
        $url = "/_xb/appearance/$revision/ext/";
        $this->get($url . 'theme.js')->assertNotFound();
        $this->get("/_xb/appearance/$revision/00")->assertOk();
        $this->get("/_xb/appearance/$revision/01")->assertNotFound();
        $manifest = json_decode(file_get_contents("$dir/manifest.json"), true);
        $extension = $manifest['extension'];
        self::assertSame(1, $extension['base_image_count']);
        self::assertSame(['assets/z.png', 'assets/a.png', 'assets/b.jpg'], $extension['asset_names']);
        self::assertSame(['lib/glow.js', 'motion.css', 'theme.js'], array_column($extension['files'], 'name'));
        self::assertSame(self::SCRIPT, file_get_contents("$dir/ext02.bin"));
        $active = $this->service->activate(...$target, acceptExtension: true);
        self::assertStringContainsString('--xb-fx-page:fade;', $active['css']);
        self::assertStringNotContainsString(self::MOTION, $active['css']);
        self::assertStringNotContainsString(self::SCRIPT, json_encode(AppearanceLibrary::read()));
        foreach (['theme.js' => self::SCRIPT, 'lib/glow.js' => 'export const glow = 1;', 'motion.css' => self::MOTION] as $name => $text) {
            $mime = $name === 'motion.css' ? 'text/css' : 'text/javascript';
            $response = $this->get($url . $name)->assertOk()->assertHeader('Content-Type', "$mime; charset=utf-8")
                ->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent($text);
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        foreach ($extension['asset_names'] as $i => $name) {
            $bytes = $this->get($url . $name)->assertOk()->assertHeader('Content-Type', 'image/webp')
                ->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
            self::assertSame(file_get_contents(sprintf('%s/%02d.webp', $dir, $i)), $bytes);
        }
        foreach (['lib/other.js', 'ext00.bin', 'config.json', 'manifest.json', 'old.zip', 'style.css'] as $name) {
            $this->get($url . $name)->assertNotFound()->assertContent('');
        }
        $next = $this->package(['theme.js' => 'void 0;'], 'lumen', '1.0.1');
        $review = $this->service->uploadZip($next);
        $this->service->uploadZip($next, $review['confirmation'], acceptExtension: true);
        $this->get($url . 'theme.js')->assertNotFound();
        self::assertDirectoryDoesNotExist($dir);
        $new = $this->target('lumen')[1];
        $this->get("/_xb/appearance/$new/ext/theme.js")->assertOk()->assertContent('void 0;');
        $this->service->activate(...$this->target('default'));
        $this->service->delete(...$this->target('lumen'));
        $this->get("/_xb/appearance/$new/ext/theme.js")->assertNotFound();
        self::assertDirectoryDoesNotExist($this->directory($new));
    }

    public function test_content_digest_is_bound_to_the_database_and_bad_revisions_can_be_removed(): void
    {
        $this->service->uploadZip($this->package(['theme.js' => 'void 1;']));
        $this->service->activate(...$this->target('lumen'), acceptExtension: true);
        $ref = AppearanceLibrary::read()['themes']['lumen'];
        $dir = $this->directory($ref->revision);
        $url = "/_xb/appearance/{$ref->revision}/ext/theme.js";
        $raw = file_get_contents("$dir/manifest.json");
        file_put_contents("$dir/ext00.bin", 'void 2;');
        $this->get($url)->assertNotFound()->assertContent('');
        $this->reject(fn () => $this->service->activate(...$this->target('lumen'), acceptExtension: true), 409);
        $tampered = json_decode($raw, true);
        $tampered['extension']['files'][0]['sha256'] = hash('sha256', 'void 2;');
        file_put_contents("$dir/manifest.json", json_encode($tampered));
        $this->get($url)->assertNotFound();
        self::assertNull($this->service->listing()['active']);
        $this->service->activate(...$this->target('default'));
        $bad = $this->service->listing()['invalidPackages'][0];
        self::assertTrue($bad['canDelete']);
        $this->service->delete($bad['id'], $bad['revision'], $bad['expected']);
        self::assertDirectoryDoesNotExist($dir);

        $this->service->uploadZip($this->package(['motion.css' => self::MOTION]));
        $ref = AppearanceLibrary::read()['themes']['lumen'];
        $dir = $this->directory($ref->revision);
        $storage = app(AppearanceStorage::class);
        $manifest = $storage->manifest($dir, $ref);
        foreach ([
            ['files' => (object) $manifest['extension']['files']], ['asset_names' => (object) []],
            ['files' => [['name' => 'lib/solo.js'] + $manifest['extension']['files'][0]]],
            ['files' => array_merge($manifest['extension']['files'], $manifest['extension']['files'])],
            ['base_image_count' => 1], ['unrecognized' => true],
        ] as $change) {
            $altered = $manifest;
            $altered['extension'] = $change + $manifest['extension'];
            $ref->manifest_sha256 = $storage->saveManifest($dir, $altered);
            $this->reject(fn () => $storage->manifest($dir, $ref), 409);
        }
    }

    public function test_unsupported_registration_does_not_create_an_empty_store(): void
    {
        $old = ['schema' => 2, 'id' => 'lumen', 'version' => '1.0.0', 'revision' => str_repeat('a', 32)];
        $library = ['active' => 'lumen', 'themes' => ['lumen' => $old]];
        DB::table('v2_settings')->insert(['name' => AppearanceLibrary::KEY, 'value' => json_encode($library)]);
        self::assertSame('unavailable', $this->service->listing()['zipStorage']);
        $this->reject(fn () => $this->service->uploadZip($this->package([])), 409);
        $this->service->activate(...$this->target('default'));
        self::assertSame($old, (array) AppearanceLibrary::read()['themes']['lumen']);
        self::assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
    }

    public function test_failed_image_conversion_reclaims_the_staged_script_and_keeps_the_original(): void
    {
        $this->service->uploadZip($this->package(['theme.js' => 'void 0;']));
        $before = $this->target('lumen');
        $broken = $this->package(['theme.js' => 'void 1;', 'assets/broken.png' => 'incomplete'], 'lumen', '1.0.1');
        $approval = $this->service->uploadZip($broken)['confirmation'];
        $this->reject(fn () => $this->service->uploadZip($broken, $approval, acceptExtension: true));
        self::assertSame($before, $this->target('lumen'));
        self::assertSame([], glob(storage_path('theme/.admin-appearances/staging/*')));
        self::assertSame([$this->directory($before[1])], glob($this->directory('*')));
    }

    public function test_extension_cleanup_after_rollback_and_uncertain_commit(): void
    {
        $this->service->uploadZip($this->package(['theme.js' => 'void 0;']));
        $old = $this->target('lumen');
        $next = $this->package(['theme.js' => 'void 1;'], 'lumen', '1.0.1');
        $approval = $this->service->uploadZip($next)['confirmation'];
        // Fail after the real UPDATE, before commit, on every supported database.
        $reject = true;
        DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $event) use (&$reject) {
            if ($reject && str_starts_with(strtolower($event->sql), 'update ')
                && in_array(AppearanceLibrary::KEY, $event->bindings, true)) {
                $reject = false;
                throw new \RuntimeException('test rollback');
            }
        });
        try {
            $this->service->uploadZip($next, $approval, acceptExtension: true);
            self::fail('Expected transaction rollback');
        } catch (\RuntimeException $e) {
            self::assertSame('test rollback', $e->getMessage());
        }
        self::assertSame($old, $this->target('lumen'));
        self::assertSame([$this->directory($old[1])], glob($this->directory('*')));
        self::assertSame([], glob(storage_path('theme/.admin-appearances/staging/*')));
        app()->instance(Setting::class, new class extends Setting {
            public function flush(): void
            {
                throw new \RuntimeException('cache unavailable');
            }
        });
        $this->reject(fn () => $this->service->uploadZip($next, $approval, acceptExtension: true), 503);
        app()->forgetInstance(Setting::class);
        self::assertCount(2, glob($this->directory('*/ext00.bin')));
        self::assertNotSame($old[1], $this->target('lumen')[1]);
    }
}
