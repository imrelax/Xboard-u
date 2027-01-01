<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\AdminAppearance\AppearanceCss;
use App\Services\AdminAppearance\AppearanceLibrary;
use App\Services\AdminAppearance\AppearanceRenderer;
use App\Services\AdminAppearance\PackageConfig;
use App\Services\AdminAppearanceService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AdminAppearanceEffectsTest extends TestCase
{
    use RefreshDatabase, BuildsAppearancePackages;

    private const CSS = '[data-xb="card"]{border-radius:16px}';
    private const ALL = [
        'menu' => 'slide', 'sidebar' => 'smooth', 'page' => 'fade', 'card' => 'rise',
        'cardHover' => 'lift', 'button' => 'press', 'dialog' => 'fade', 'dropdown' => 'fade',
        'tableRow' => 'highlight',
    ];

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

    private function package(?array $effects, string $version = '1.0.0'): string
    {
        $config = json_decode($this->metadata('aurora', $version), true);
        // The field name was valid before the ZIP effects declaration existed.
        $config['configs'] = [[
            'field_name' => 'effects', 'field_type' => 'select', 'label' => 'Glass', 'bind' => 'glass.opacity',
            'select_options' => ['0.10' => 'Low', '1.00' => 'Solid'], 'default_value' => '1.00',
        ]];
        if ($effects !== null) {
            $config['effects'] = $effects;
        }
        return $this->zip(['config.json' => json_encode($config, JSON_THROW_ON_ERROR), 'style.css' => self::CSS]);
    }

    private function target(): array
    {
        $card = $this->service->listing()['themes'][1];
        return [$card['id'], $card['revision'], $card['expected']];
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            self::fail('Invalid declaration accepted');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getCode());
        }
    }

    public function test_only_zip_objects_can_select_the_fixed_presets(): void
    {
        $config = substr($this->metadata(), 0, -1) . ',"effects":';
        foreach ([
            'null', 'false', '[]', '{}', '{"other":1}', '{"0":{}}',
            '{"interactions":null}', '{"interactions":{"other":"fade"}}',
            '{"interactions":[]}', '{"interactions":{}}', '{"interactions":{"page":true}}',
            '{"interactions":{"card":"fade"}}', '{"interactions":{"Card":"rise"}}',
            '{"interactions":{"page":"fade","page":"fade"}}',
        ] as $json) {
            $this->reject(fn () => $this->service->uploadZip($this->zip([
                'config.json' => $config . $json . '}', 'style.css' => self::CSS,
            ])));
        }
        $legacy = json_decode(file_get_contents(base_path('docs/admin-appearances/purple.json')), true);
        $legacy['effects'] = ['overlay' => ['type' => 'rain']];
        $this->reject(fn () => $this->service->upload(json_encode($legacy)));
        self::assertEmpty(AppearanceLibrary::read()['themes']);
        self::assertEmpty(glob(storage_path('theme/.admin-appearances/releases/*')));
    }

    public function test_unknown_effects_do_not_install_or_change_an_existing_revision(): void
    {
        foreach (['rain', 'snow', 'stars', 'flow'] as $type) {
            $effects = ['overlay' => ['type' => $type]];
            $this->reject(fn () => $this->service->uploadZip($this->package($effects)));
        }
        self::assertEmpty(AppearanceLibrary::read()['themes']);
        $this->service->uploadZip($this->package(['interactions' => self::ALL]));
        $original = $this->target();
        $mixed = ['interactions' => self::ALL, 'overlay' => ['type' => 'rain']];
        $this->reject(fn () => $this->service->uploadZip($this->package($mixed, '1.1.0')));
        $this->reject(fn () => PackageConfig::validate(json_decode($this->metadata(), true) + ['effects' => $mixed]));
        self::assertSame($original, $this->target());
    }

    public function test_active_updates_and_settings_apply_the_entire_revision_without_private_fields_in_the_list(): void
    {
        $this->service->uploadZip($this->package(null));
        $old = $this->service->activate(...$this->target());
        self::assertStringNotContainsString('--xb-fx-', $old['css']);
        $values = ['theme_color' => 'default', 'background_url' => '', 'custom' => ['effects' => '0.10']];
        $this->service->saveSettings(...[...$this->target(), $values]);
        $previous = $this->service->currentCss();
        foreach ([
            ['interactions' => self::ALL],
            ['interactions' => ['menu' => 'slide', 'button' => 'press']],
            ['interactions' => ['page' => 'fade']],
            null,
        ] as $index => $declaration) {
            $version = '1.1.' . $index;
            $zip = $this->package($declaration, $version);
            $prompt = $this->service->uploadZip($zip);
            self::assertTrue($prompt['active']);
            self::assertSame([], $prompt['reset_fields']);
            self::assertSame($previous, $this->service->currentCss());
            $result = $this->service->uploadZip($zip, $prompt['confirmation']);
            self::assertSame($version, $result['version']);
            self::assertNotSame($prompt['revision'], $result['revision']);
            self::assertSame(['theme_color' => 'default', 'background_url' => ''], $result['settings']);
            $css = $result['css'];
            self::assertSame($css, $this->service->currentCss());
            self::assertSame($css, $this->service->saveSettings(...[...$this->target(), $values])['css']);
            self::assertSame($declaration !== null, str_contains($css, '--xb-fx-version:1;'));
            self::assertSame($declaration === null ? 0 : 1 + count($declaration['interactions']), substr_count($css, '--xb-fx-'));
            foreach (self::ALL as $key => $preset) {
                $suffix = strtolower(preg_replace('/[A-Z]/', '-$0', $key));
                self::assertSame(isset($declaration['interactions'][$key]), str_contains($css, "--xb-fx-$suffix:$preset;"));
            }
            $state = AppearanceLibrary::read();
            self::assertCount(5, (array) $state['themes']['aurora']);
            self::assertSame('0.10', $state['settings']['aurora']->custom->effects);
            self::assertArrayNotHasKey('effects', $this->service->listing()['themes'][1]);
            $previous = $css;
        }
    }

    public function test_inactive_update_waits_for_activation_and_invalid_disk_effects_are_isolated(): void
    {
        $this->service->uploadZip($this->package(null));
        $zip = $this->package(['interactions' => ['menu' => 'slide']], '1.1.0');
        $prompt = $this->service->uploadZip($zip);
        self::assertFalse($prompt['active']);
        self::assertTrue($this->service->uploadZip($zip, $prompt['confirmation']));
        self::assertSame('', $this->service->currentCss());
        $active = $this->service->activate(...$this->target());
        self::assertStringContainsString('--xb-fx-menu:slide;', $active['css']);
        $path = storage_path('theme/.admin-appearances/releases/' . $active['revision'] . '/manifest.json');
        $manifest = json_decode(file_get_contents($path), true);
        self::assertCount(6, $manifest);
        $manifest['config']['effects']['interactions']['menu'] = 'invalid';
        file_put_contents($path, json_encode($manifest));
        self::assertSame('', $this->service->currentCss());
        self::assertSame('aurora', $this->service->listing()['invalidPackages'][0]['id']);
        self::assertSame('aurora', AppearanceLibrary::read()['active']);
        self::assertFileExists($path);
    }

    public function test_css_budget_includes_the_markers(): void
    {
        $manifest = ['revision' => str_repeat('a', 32), 'extension' => ['base_image_count' => 0], 'config' => [],
            'rules' => (new AppearanceCss())->compile(self::CSS)['rules']];
        $css = AppearanceRenderer::render($manifest, '');
        $variables = str_repeat(' ', 98304 - strlen($css));
        self::assertSame(98304, strlen(AppearanceRenderer::render($manifest, $variables)));
        $manifest['config']['effects'] = ['interactions' => ['page' => 'fade']];
        $this->reject(fn () => AppearanceRenderer::render($manifest, $variables));
    }
}
