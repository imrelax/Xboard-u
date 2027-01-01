<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AdminAppearance\AppearanceCss;
use App\Services\AdminAppearance\AppearancePackage;
use App\Services\AdminAppearance\AppearanceStorage;
use App\Services\AdminAppearance\PackageConfig;
use App\Services\AdminAppearanceService;
use App\Support\Setting;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAppearanceBindingsTest extends TestCase
{
    use RefreshDatabase, BuildsAppearancePackages;

    private const CSS = '[data-xb="card"]{border-radius:16px;background-color:#FAFDFF}'
        . ':root.dark [data-xb="card"]{background-color:rgba(15,34,58,0.88)}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateStorage();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    private function field(string $key = 'shape', string $bind = 'card.radius', array $options = []): array
    {
        return [
            'field_name' => $key, 'field_type' => 'select', 'label' => 'Corner', 'bind' => $bind,
            'select_options' => ['inherit' => 'Original'] + ($options ?: ['8px' => 'Small', '20px' => 'Large']),
            'default_value' => 'inherit',
        ];
    }

    private function config(mixed $configs, string $version = '1.0.0'): string
    {
        return json_encode(json_decode($this->metadata('aurora', $version), true) + ['configs' => $configs], JSON_THROW_ON_ERROR);
    }

    private function reject(callable $call, string $path = 'configs'): void
    {
        try {
            $call();
            self::fail('Invalid declaration accepted');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString($path, $e->getMessage());
        }
    }

    public function test_declarations_keep_author_order_and_do_not_change_legacy_packages(): void
    {
        $this->assertArrayNotHasKey('configs', PackageConfig::parse($this->metadata()));
        $colors = ['field_name' => 'theme_color', 'select_options' => ['blue' => 'Lake', 'default' => 'Theme']];
        $field = $this->field();
        foreach ([[$colors], [$field], [$field, $colors], [['field_name' => 'background_url'], $colors]] as $fields) {
            $data = PackageConfig::parse($this->config($fields));
            $this->assertSame($fields, $data['configs']);
            $this->assertSame($data, PackageConfig::validate($data));
        }
        $trim = PackageConfig::parse($this->config([['label' => ' Corner '] + $field]));
        $this->assertSame('Corner', $trim['configs'][0]['label']);
    }

    public function test_invalid_field_types_labels_names_and_machine_values_are_rejected(): void
    {
        $f = $this->field();
        $color = ['field_name' => 'theme_color'];
        foreach ([null, [], (object) [$f], 'x', [$f, $f], [$f, ['field_name' => 'other'] + $f],
            [null], [$color, $color], [['field_name' => 'background_url', 'default_value' => 'x']],
            [['extra' => true] + $f], [['field_name' => 'constructor'] + $f], [['field_name' => 'custom_html'] + $f],
            [['field_name' => 'theme_color'] + $f], [['field_name' => 'a.b'] + $f], [['field_type' => 'input'] + $f],
            [['bind' => 'button.color'] + $f], [['label' => '<b>Hello</b>'] + $f], [['label' => str_repeat('光', 41)] + $f],
            [['select_options' => ['8px' => 'Same', '9px' => ' Same ']] + $f], [['select_options' => ['8px' => 'x']] + $f],
            [['default_value' => 8] + $f], [['default_value' => '10px'] + $f]] as $fields) {
            $this->reject(fn () => PackageConfig::parse($this->config($fields)));
        }
        foreach ([['blue' => 'Lake', 'black' => 'Black'], ['default' => 'T', 'black' => 'Black'],
            ['default' => 'T', 'green' => ' T '], ['default' => 'T', 'blue' => '  '],
            ['default' => 'T', 'blue' => '<img>'], ['default' => 'T', 'blue' => str_repeat('蓝', 33)]] as $options) {
            $this->reject(fn () => PackageConfig::parse($this->config([$color + ['select_options' => $options]])));
        }
        $duplicate = str_replace('"8px":', '"\u0038px":"Again","8px":', $this->config([$f]));
        $this->reject(fn () => PackageConfig::parse($duplicate), '8px');
        foreach (['08px', '-0px', '0', '8PX', '8px ', '+8px', '999px', '25px'] as $key) {
            $this->reject(fn () => PackageConfig::parse($this->config([$this->field(options: [$key => 'x'])])));
        }
        $this->assertNotEmpty(PackageConfig::parse($this->config([$this->field(options: ['0px' => 'Square'])])));
        foreach (['sidebar.opacity', 'card.opacity', 'glass.opacity'] as $binding) {
            foreach (['0.09', '.10', '0.100', '0.8', '1', '1.01'] as $key) {
                $this->reject(fn () => PackageConfig::parse($this->config([$this->field('alpha', $binding, [$key => 'x'])])));
            }
        }
        $this->reject(fn () => PackageConfig::parse($this->config([$this->field('blur', 'card.blur', ['0px' => 'x'])])));
    }

    public function test_script_bindings_require_an_entry_point_and_distinct_typed_parameters(): void
    {
        $toggle = ['field_type' => 'switch', 'field_name' => 'show', 'label' => 'Show', 'group' => 'Motion',
            'bind' => 'script.enabled', 'default_value' => true];
        $select = ['field_name' => 'rate', 'field_type' => 'select', 'label' => 'Rate', 'bind' => 'script.speed',
            'enabled_by' => 'show', 'select_options' => ['0.50' => 'Half', 'auto' => 'Automatic'], 'default_value' => 'auto'];
        $fields = [$toggle, $select];
        $this->assertSame($fields, PackageConfig::parse($this->config($fields), true)['configs']);
        foreach ([[], ['motion.css' => 'body{color:black}']] as $extra) {
            $file = $this->zip($extra + ['config.json' => $this->config($fields), 'style.css' => self::CSS]);
            $this->reject(fn () => app(AdminAppearanceService::class)->uploadZip($file));
        }
        foreach ([[$select, $toggle], [$toggle, ['bind' => 'script.enabled'] + $select],
            [['default_value' => 'false'] + $toggle], [['bind' => 'card.radius'] + $toggle],
            [['select_options' => []] + $toggle], [['group' => '<b>'] + $toggle],
            [['bind' => 'script.constructor'] + $toggle], [['bind' => 'script.a.b'] + $toggle],
            [$toggle, ['enabled_by' => 'missing'] + $select], [$toggle, ['enabled_by' => 'show'] + $this->field()],
            [$toggle, ['select_options' => ['auto' => 'Auto', '1' => 'Extra']] + $select]] as $invalid) {
            $this->reject(fn () => PackageConfig::parse($this->config($invalid), true));
        }
    }

    public function test_script_form_limits_and_reset_review_use_the_complete_ordered_declaration(): void
    {
        $options = [];
        for ($i = 0; $i < 16; ++$i) {
            $options["option$i"] = "Choice $i";
        }
        $field = fn ($i) => ['field_name' => "key$i", 'bind' => "script.param$i", 'field_type' => 'switch',
            'label' => "Setting $i", 'default_value' => false];
        $fields = array_map($field, range(0, 30));
        $fields[] = ['field_name' => 'preset', 'field_type' => 'select', 'bind' => 'script.preset', 'label' => 'Preset',
            'select_options' => $options, 'default_value' => 'option0'];
        $this->reject(fn () => PackageConfig::parse($this->config([...$fields, $field(32)]), true));
        $extra = $fields;
        $extra[31]['select_options']['extra'] = 'Extra';
        $this->reject(fn () => PackageConfig::parse($this->config($extra), true));
        $api = $this->admin();
        $file = $this->zip(['config.json' => $this->config($fields), 'style.css' => self::CSS, 'theme.js' => 'export {}']);
        $this->upload($api, $file)->assertOk();
        $this->getJson($api)->assertJsonCount(32, 'data.themes.1.configs')->assertJsonCount(16, 'data.themes.1.configs.31.select_options');
        $choices = array_fill_keys(array_column($fields, 'field_name'), true);
        $choices['preset'] = 'option15';
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values($choices)])->assertOk();
        $this->upload($api, $this->pack(null, '1.1.0'))->assertOk()
            ->assertJsonPath('data.reset_fields', array_column($fields, 'field_name'));
    }

    public function test_script_choices_preserve_false_and_disabled_values_across_compatible_updates(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $toggle = ['field_type' => 'switch', 'field_name' => 'show', 'label' => 'Show',
            'bind' => 'script.enabled', 'default_value' => true];
        $select = ['field_name' => 'rate', 'field_type' => 'select', 'label' => 'Rate', 'bind' => 'script.speed',
            'enabled_by' => 'show', 'select_options' => ['0.50' => 'Half', 'auto' => 'Automatic'], 'default_value' => 'auto'];
        $pack = fn ($version, $switch) => $this->zip(['config.json' => $this->config([$switch, $select], $version),
            'style.css' => self::CSS, 'theme.js' => 'export {}']);
        $this->upload($api, $pack('1.0.0', $toggle))->assertOk();
        $this->postJson("$api/activate", $this->target() + ['accept_extension' => '1'])->assertOk();
        $initial = $service->currentAppearance();
        $this->assertSame(['enabled' => true, 'speed' => 'auto'], $initial['settings']['script']);
        $choices = ['show' => false, 'rate' => '0.50'];
        foreach ([['show' => 'false'], ['show' => 0], ['show' => null], ['rate' => false], ['rate' => 'missing']] as $bad) {
            $this->postJson("$api/settings", $this->target() + ['settings' => $this->values($bad + $choices)])->assertStatus(422);
        }
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values($choices)])
            ->assertOk()->assertJsonPath('data.settings.custom.show', false);
        $this->assertSame($choices, $this->library()['settings']['aurora']['custom']);
        $this->assertSame($initial['css'], $service->currentCss());
        $file = $pack('1.1.0', $toggle);
        $review = $this->upload($api, $file)->assertOk()->assertJsonPath('data.reset_fields', [])->json('data');
        $this->upload($api, $file, ['confirmation' => $review['confirmation'], 'accept_extension' => '1'])->assertOk();
        $this->assertSame(['enabled' => false, 'speed' => '0.50'], $service->currentAppearance()['settings']['script']);
        $this->upload($api, $pack('1.2.0', ['bind' => 'script.other'] + $toggle))
            ->assertOk()->assertJsonPath('data.reset_fields', ['show']);
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values(['show' => true, 'rate' => 'auto'])])
            ->assertOk();
        $this->assertArrayNotHasKey('aurora', $this->library()['settings'] ?? []);
    }

    public function test_card_opacity_accepts_lower_declared_steps_and_preserves_each_mode_and_fallback(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $field = $this->field('alpha', 'card.opacity', [
            '0.10' => '10%', '0.25' => '25%', '0.50' => '50%', '0.60' => '60%', '0.69' => '69%', '1.00' => 'Solid',
        ]);
        $this->upload($api, $this->pack([$field]))->assertOk();
        $original = $this->postJson("$api/activate", $this->target())->assertOk()->json('data.css');
        foreach (['0.10', '0.25', '0.50', '0.60', '0.69', '1.00'] as $alpha) {
            $values = $this->values(['alpha' => $alpha]);
            $css = $this->postJson("$api/settings", $this->target() + ['settings' => $values])
                ->assertOk()->assertJsonPath('data.settings', $values)->json('data.css');
            $this->assertStringContainsString("rgba(250,253,255,$alpha)", $css);
            $this->assertStringContainsString("rgba(15,34,58,$alpha)", $css);
            $this->assertSame($alpha, $this->library()['settings']['aurora']['custom']['alpha']);
            $this->assertSame($css, $service->currentCss());
            if ($alpha !== '1.00') {
                $this->assertStringContainsString('prefers-reduced-transparency:reduce', $css);
                $this->assertStringContainsString('background-color:var(--card)', $css);
            }
        }
        // A value in the supported range still has to be declared by this theme.
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values(['alpha' => '0.35'])])
            ->assertStatus(422);
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values(['alpha' => 'inherit'])])
            ->assertOk()->assertJsonPath('data.css', $original);
        $this->assertArrayNotHasKey('settings', $this->library());
    }

    public function test_sidebar_opacity_is_independent_of_card_opacity_and_keeps_each_modes_color(): void
    {
        $api = $this->admin();
        $fields = [
            $this->field('side', 'sidebar.opacity', ['0.10' => '10%', '0.24' => '24%', '1.00' => 'Solid']),
            $this->field('card', 'card.opacity', ['0.25' => '25%']),
        ];
        $style = self::CSS . '[data-xb="sidebar"]{background-color:#F6FBFF;backdrop-filter:blur(16px)}'
            . ':root.dark [data-xb="sidebar"]{background-color:rgba(12,30,52,0.88)}';
        $this->upload($api, $this->pack($fields, css: $style))->assertOk();
        $this->postJson("$api/activate", $this->target())->assertOk();

        foreach (['0.10', '0.24', '1.00', 'inherit'] as $side) {
            $values = $this->values(['side' => $side, 'card' => '0.25']);
            $css = $this->postJson("$api/settings", $this->target() + ['settings' => $values])
                ->assertOk()->assertJsonPath('data.settings', $values)->json('data.css');
            $this->assertStringContainsString($side === 'inherit' ? '#F6FBFF' : "rgba(246,251,255,$side)", $css);
            $this->assertStringContainsString($side === 'inherit' ? 'rgba(12,30,52,0.88)' : "rgba(12,30,52,$side)", $css);
            $this->assertStringContainsString('backdrop-filter:blur(16px)', $css);
            $this->assertStringContainsString('rgba(15,34,58,0.25)', $css);
            $this->assertSame($css, app(AdminAppearanceService::class)->currentCss());
        }
        $this->assertSame(['card' => '0.25'], $this->library()['settings']['aurora']['custom']);
    }

    public function test_opacity_validates_both_modes_before_asking_for_confirmation_or_allocating_storage(): void
    {
        foreach (['card', 'sidebar'] as $part) {
            $field = $this->field('alpha', "$part.opacity", ['0.80' => 'Glass']);
            $style = '[data-xb="' . $part . '"]{background-color:#FAFDFF}'
                . ':root.dark [data-xb="' . $part . '"]{background-color:var(--card)}';
            $zip = $this->pack([$field], css: $style);
            $this->reject(fn () => app(AppearancePackage::class)->prepare($zip, [new AppearanceCss(), 'compile'],
                fn () => self::fail('Unexpected staging or review')), "dark / $part.background-color");
        }
    }

    public function test_shared_glass_is_opt_in_and_cannot_compete_with_per_surface_choices(): void
    {
        $global = $this->field('alpha', 'glass.opacity', ['0.10' => 'Light']);
        $blur = $this->field('blur', 'glass.blur', ['none' => 'Off']);
        foreach (['sidebar.opacity', 'card.opacity', 'sidebar.blur', 'card.blur'] as $bind) {
            $option = str_ends_with($bind, '.blur') ? '6px' : '0.50';
            $local = $this->field('local', $bind, [$option => 'Original value']);
            foreach ([[$global, $local], [$local, $blur]] as $fields) {
                $this->reject(fn () => PackageConfig::parse($this->config($fields)));
            }
        }
        foreach (['0px', '6', '21px', 'blur(6px)'] as $value) {
            $this->reject(fn () => PackageConfig::parse($this->config([$this->field('blur', 'glass.blur', [$value => 'X'])])));
        }
    }

    public function test_shared_glass_preserves_colors_and_protects_overlaid_text_without_fading_controls(): void
    {
        $api = $this->admin();
        $fields = [
            $this->field('opacity', 'glass.opacity', ['0.10' => '10%', '1.00' => 'Opaque']),
            $this->field('blur', 'glass.blur', ['none' => 'Off', '2px' => 'Low', '6px' => 'Soft', '16px' => 'High']),
        ];
        $style = self::CSS . '[data-xb="dialog"]{background-color:var(--card);border-radius:14px}'
            . '[data-xb="input"]{background-color:#FFFFFF}[data-xb="sidebar"]{backdrop-filter:blur(8px)}';
        $this->upload($api, $this->pack($fields, css: $style))->assertOk();
        $original = $this->postJson("$api/activate", $this->target())->assertOk()->json('data.css');
        $this->assertStringNotContainsString('color-mix(', $original);
        $save = function (string $opacity, string $blur) use ($api): string {
            $values = $this->values(compact('opacity', 'blur'));
            $css = $this->postJson("$api/settings", $this->target() + ['settings' => $values])
                ->assertOk()->assertJsonPath('data.settings', $values)->json('data.css');
            $this->assertSame($css, app(AdminAppearanceService::class)->currentCss());
            return $css;
        };
        foreach (['none', '2px', '6px', '16px'] as $blur) {
            $css = $save('0.10', $blur);
            $this->assertStringContainsString('color-mix(in srgb,#FAFDFF 10%,transparent)', $css);
            $this->assertStringContainsString('color-mix(in srgb,rgb(15,34,58) 10%,transparent)', $css);
            $this->assertStringContainsString('color-mix(in srgb,var(--card) 10%,transparent)', $css);
            $this->assertStringContainsString('background-color:#FFFFFF;', $css);
            $this->assertStringContainsString('prefers-reduced-transparency:reduce', $css);
            $this->assertStringContainsString('backdrop-filter:blur(1px)', $css);
            $this->assertStringContainsString('--xb-heading:transparent;', $css);
            $this->assertStringContainsString('.recharts-tooltip-item>span{color:var(--popover-foreground);}', $css);
            $this->assertStringContainsString('.recharts-default-tooltip:not([data-xb-protected="true"]){background-color:color-mix(', $css);
            $this->assertStringContainsString(':root:not(.dark) [data-xb-dialog-overlay]', $css);
            $this->assertStringNotContainsString(':root.dark [data-xb-dialog-overlay]', $css);
            foreach ([':root.dark ', ':root:not(.dark) '] as $mode) {
                foreach (['sidebar', 'card', 'header', 'dialog', 'popover', 'dropdown', 'select-panel', 'tooltip'] as $part) {
                    $selector = $mode . '[data-xb="' . $part . '"]:not([data-xb-protected="true"])';
                    $floor = in_array($part, ['sidebar', 'card', 'header'], true) ? 0 : 6;
                    $strength = max((int) $blur, $floor);
                    $effect = $strength ? "blur({$strength}px)" : 'none';
                    $this->assertMatchesRegularExpression('~' . preg_quote($selector, '~')
                        . '\{background-color:color-mix\([^{}]+;backdrop-filter:' . preg_quote($effect, '~') . ';~', $css);
                }
            }
        }
        $solid = $save('1.00', '16px');
        $this->assertStringNotContainsString('color-mix(', $solid);
        $this->assertStringNotContainsString('backdrop-filter:blur(', $solid);
        $this->assertStringNotContainsString('data-xb-dialog-overlay', $solid);
        $this->assertSame($original, $save('inherit', 'inherit'));
    }

    public function test_upgrade_resets_replaced_bindings_and_keeps_only_matching_choices(): void
    {
        $api = $this->admin();
        $old = [
            $this->field('a', 'sidebar.opacity', ['0.10' => 'Low', '0.80' => 'High']),
            $this->field('b', 'card.opacity', ['0.10' => 'Low', '0.80' => 'High']),
            $this->field('c', 'sidebar.blur', ['none' => 'Off', '6px' => 'Soft']),
            $this->field('d', 'card.blur', ['none' => 'Off', '6px' => 'Soft']),
            $this->field(),
        ];
        $new = [
            ['default_value' => '0.80'] + $this->field('opacity', 'glass.opacity', ['0.10' => 'Low', '0.80' => 'High']),
            ['default_value' => '6px'] + $this->field('blur', 'glass.blur', ['none' => 'Off', '6px' => 'Soft']),
            $this->field(),
        ];
        $this->upload($api, $this->pack($old, css: self::CSS . '[data-xb="sidebar"]{background-color:#FFFFFF}'))->assertOk();
        $this->postJson("$api/activate", $this->target())->assertOk();
        $next = $this->pack($new, '1.1.0');
        $save = function (string $b) use ($api): void {
            $v = $this->values(['a' => '0.10', 'b' => $b, 'c' => 'inherit', 'd' => 'none', 'shape' => '20px']);
            $this->postJson("$api/settings", $this->target() + ['settings' => $v])->assertOk();
        };
        $save('0.80');
        $before = $this->library();
        $review = $this->upload($api, $next)->assertOk()->assertJsonPath('data.reset_fields', ['a', 'b', 'd'])->json('data');
        $this->upload($api, $next, ['confirmation' => $review['confirmation']])->assertStatus(409);
        $this->assertSame($before, $this->library());
        $save('0.10');
        $this->upload($api, $next, ['confirmation' => $review['confirmation'], 'accept_resets' => '1'])->assertStatus(409);
        $review = $this->upload($api, $next)->assertOk()
            ->assertJsonPath('data.reset_fields', ['a', 'b', 'd'])->json('data');
        $this->upload($api, $next, ['confirmation' => $review['confirmation'], 'accept_resets' => '1'])->assertOk()
            ->assertJsonPath('data.version', '1.1.0');
        $this->assertSame(['shape' => '20px'], $this->library()['settings']['aurora']['custom']);
    }

    public function test_all_bindings_survive_independent_manifest_reads_without_leaking_objects(): void
    {
        $fields = [
            ['field_name' => 'theme_color'], ['field_name' => 'background_url'],
            $this->field('width', 'sidebar.width', ['248px' => 'Regular']),
            $this->field('gap', 'sidebar.margin', ['0px' => 'Flush']),
            $this->field('side', 'sidebar.opacity', ['0.10' => '10%']),
            $this->field('blur', 'sidebar.blur', ['16px' => 'Blur']),
            $this->field('shape', 'menu.radius', ['999px' => 'Pill']),
            $this->field('space', 'menu.padding', ['8px' => 'Regular']),
            $this->field('radius'), $this->field('alpha', 'card.opacity', ['0.80' => 'Glass']),
            $this->field('glass', 'card.blur', ['none' => 'Off']),
        ];
        $storage = app(AppearanceStorage::class);
        $disk = $storage->inspect([]);
        $zip = $this->pack($fields, css: self::CSS . '[data-xb="sidebar"]{background-color:#FFFFFF}');
        $stage = $storage->begin($disk, []);
        [$ref, $manifest] = app(AppearancePackage::class)->prepare($zip, [new AppearanceCss(), 'compile'],
            fn () => $stage);
        $this->assertSame($fields, $manifest['config']['configs']);
        $this->assertSame($manifest, $storage->manifest($stage['path'], $ref));
        $this->assertCount(6, $manifest);
        $disk = $storage->inspect([]);
        $storage->publish($disk, $stage);
        $path = $disk->root . '/releases/' . $ref->revision;
        $this->assertSame($manifest, $storage->manifest($path, $ref));
        $manifest['config']['configs'] = (object) $fields;
        $ref->manifest_sha256 = $storage->saveManifest($path, $manifest);
        $this->reject(fn () => $storage->manifest($path, $ref));
    }

    private function admin(): string
    {
        $this->actingAs(User::create([
            'email' => uniqid() . '@example.test', 'password' => 'test', 'uuid' => Helper::guid(true),
            'token' => Helper::guid(), 'is_admin' => true, 'banned' => false,
        ]), 'sanctum');
        $path = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        return "/api/v2/$path/theme/appearance";
    }

    private function pack(?array $fields, string $version = '1.0.0', string $css = self::CSS): string
    {
        return $this->zip([
            'config.json' => $fields === null ? $this->metadata('aurora', $version) : $this->config($fields, $version),
            'style.css' => $css,
        ]);
    }

    private function target(string $id = 'aurora'): array
    {
        $card = collect(app(AdminAppearanceService::class)->listing()['themes'])->firstWhere('id', '===', $id);
        return array_intersect_key($card, array_flip(['id', 'revision', 'expected']));
    }

    private function library(): array
    {
        return json_decode(DB::table('v2_settings')->where('name', 'admin_appearance')->value('value'), true);
    }

    private function values(array $choices = [], string $color = 'default', string $url = ''): array
    {
        return ['theme_color' => $color, 'background_url' => $url, 'custom' => $choices];
    }

    public function test_sparse_settings_are_isolated_and_inherit_is_distinct_from_the_author_default(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $fields = [['field_name' => 'theme_color'], ['default_value' => '8px'] + $this->field()];
        $service->uploadZip($this->pack($fields));
        $old = $this->target();
        $this->getJson($api)->assertOk()->assertJsonPath('data.themes.1.configs', $fields)
            ->assertJsonPath('data.themes.1.settings.custom.shape', '8px');
        $values = $this->values(['shape' => '20px'], 'blue');
        $this->postJson("$api/settings", $old + ['settings' => $values])->assertOk()->assertJsonPath('data', true);
        $this->assertSame('default', $this->library()['active']);
        $this->postJson("$api/settings", $old + ['settings' => $values])->assertStatus(409);
        $response = $this->postJson("$api/activate", $this->target())->assertOk()
            ->assertJsonPath('data.revision', $old['revision'])->assertJsonPath('data.settings', $values);
        $this->assertStringContainsString('border-radius:20px', $response->json('data.css'));
        $this->assertSame($values, $this->library()['settings']['aurora']);
        $other = $this->target('default');
        foreach (['inherit' => '16px', '8px' => '8px'] as $choice => $css) {
            $next = $this->values(['shape' => $choice]);
            $changed = $this->postJson("$api/settings", $this->target() + ['settings' => $next])->assertOk()
                ->assertJsonPath('data.revision', $old['revision'])->assertJsonPath('data.settings', $next);
            $this->assertStringContainsString("border-radius:$css", $changed->json('data.css'));
            if ($choice === 'inherit') {
                $this->assertSame($next, $this->library()['settings']['aurora']);
                $this->postJson("$api/settings", $other + ['settings' => [
                    'theme_color' => 'green', 'background_url' => '',
                ]])->assertOk();
            }
        }
        $this->assertSame(['default'], array_keys($this->library()['settings']));
        $this->assertSame('green', $this->library()['settings']['default']['theme_color']);
        $this->assertCount(5, $this->library()['themes']['aurora']);
    }

    public function test_settings_patch_merged_rules_in_both_modes_and_do_not_leak_to_the_public_runtime(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $fields = [
            $this->field('width', 'sidebar.width', ['220px' => 'Small']),
            $this->field('menu', 'menu.radius', ['12px' => 'Round']),
            $this->field('alpha', 'card.opacity', ['0.80' => 'Glass']), $this->field(),
        ];
        $service->uploadZip($this->pack($fields));
        $before = $this->postJson("$api/activate", $this->target())->assertOk()->json('data.css');
        $values = $this->values(['width' => '220px', 'menu' => '12px', 'alpha' => '0.80', 'shape' => 'inherit']);
        $response = $this->postJson("$api/settings", $this->target() + ['settings' => $values])->assertOk()
            ->assertJsonPath('data.settings', $values);
        $css = $response->json('data.css');
        foreach (['--xb-sidebar-width:220px', 'border-radius:12px', 'rgba(250,253,255,0.80)', 'rgba(15,34,58,0.80)'] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
        $this->assertSame(['width' => '220px', 'menu' => '12px', 'alpha' => '0.80'], $this->library()['settings']['aurora']['custom']);
        $this->assertSame([
            'css' => $css, 'settings' => ['theme_color' => 'default', 'background_url' => ''],
            'descriptor' => ['id' => 'aurora', 'revision' => $this->target()['revision'], 'extension' => 'none'],
        ], $service->currentAppearance());
        $form = $this->values(array_fill_keys(array_keys($values['custom']), 'inherit'));
        $this->postJson("$api/settings", $this->target() + ['settings' => $form])->assertOk()->assertJsonPath('data.css', $before);
        $this->assertArrayNotHasKey('settings', $this->library());
    }

    public function test_only_complete_choices_allowed_by_the_active_revision_can_be_saved(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $service->uploadZip($this->pack([['field_name' => 'theme_color', 'select_options' => [
            'default' => 'Original', 'blue' => 'Blue',
        ]], $this->field()]));
        $this->postJson("$api/activate", $this->target())->assertOk();
        $before = [$this->library(), $service->currentAppearance()];
        $target = $this->target();
        $good = $this->values(['shape' => '8px']);
        foreach ([null, [], 'bad', $this->values(), ['custom' => null] + $good, ['author' => 'x'] + $good,
            ['theme_color' => 'green'] + $good, ['background_url' => 'https://example.test/a'] + $good,
            $this->values(['shape' => '9px']), $this->values(['shape' => 8]),
            $this->values(['shape' => '8px', 'unknown' => 'x']), $this->values(['8px'])] as $invalid) {
            $this->postJson("$api/settings", $target + ['settings' => $invalid])->assertStatus(422);
        }
        $this->postJson("$api/settings", $target + ['settings' => $good, 'configs' => []])->assertStatus(422);
        $this->postJson("$api/activate", $target + ['settings' => $good])->assertStatus(422);
        $this->postJson("$api/delete", $target + ['bind' => 'card.radius'])->assertStatus(422);
        $this->post("$api/upload", ['file' => UploadedFile::fake()->createWithContent('theme.json',
            json_encode(['schema' => 1, 'id' => 'violet', 'name' => 'Purple',
                'light' => ['primary' => '#772299'], 'configs' => [$this->field()]]))],
            ['Accept' => 'application/json'])->assertStatus(422);
        $this->postJson("$api/settings", $target + ['settings' => ['theme_color' => 'blue', 'background_url' => '']])
            ->assertStatus(409);
        $this->postJson("$api/settings", $this->target('default') + ['settings' => $good])->assertStatus(422);
        $this->assertSame($before, [$this->library(), $service->currentAppearance()]);
    }

    public function test_only_system_references_still_require_an_explicit_empty_object(): void
    {
        $api = $this->admin();
        app(AdminAppearanceService::class)->uploadZip($this->pack([['field_name' => 'background_url']]));
        $target = $this->target();
        $response = $this->getJson($api)->assertOk();
        $this->assertIsObject(json_decode($response->getContent())->data->themes[1]->settings->custom);
        $this->postJson("$api/settings", $target + ['settings' => $this->values(['oops'])])->assertStatus(422);
        $this->postJson("$api/settings", $target + ['settings' => $this->values([], 'blue')])->assertStatus(422);
        $this->postJson("$api/settings", $target + ['settings' => ['custom' => (object) []] + $this->values()])->assertOk();
        $response = $this->postJson("$api/activate", $target)->assertOk();
        $this->assertIsObject(json_decode($response->getContent())->data->settings->custom);
    }

    private function upload(string $api, string $zip, array $params = [])
    {
        return $this->post("$api/upload", $params + [
            'file' => UploadedFile::fake()->createWithContent('example.zip', file_get_contents($zip)),
        ], ['Accept' => 'application/json']);
    }

    public function test_active_upgrade_both_directions_preserves_only_valid_explicit_settings(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $service->uploadZip($this->pack(null));
        $base = ['theme_color' => 'blue', 'background_url' => 'https://example.test/bluesky.webp'];
        $this->postJson("$api/settings", $this->target() + ['settings' => $base])->assertOk();
        $this->postJson("$api/activate", $this->target())->assertOk();
        $old = $this->target();
        $dynamic = [['field_name' => 'theme_color'], ['field_name' => 'background_url'], $this->field()];
        $new = $this->pack($dynamic, '1.1.0');
        $review = $this->upload($api, $new)->assertOk()->assertJsonPath('data.reset_fields', [])->json('data');
        $this->assertSame($old, $this->target());
        $reply = $this->upload($api, $new, ['confirmation' => $review['confirmation']])->assertOk()
            ->assertJsonPath('data.active', 'aurora')->assertJsonPath('data.version', '1.1.0')
            ->assertJsonPath('data.settings', $base)->json('data');
        $this->assertNotSame($old['revision'], $reply['revision']);
        $this->postJson("$api/settings", $this->target() + ['settings' => $base])->assertStatus(409);
        $this->postJson("$api/settings", $this->target() + [
            'settings' => $base + ['custom' => ['shape' => '20px']],
        ])->assertOk();
        $legacy = $this->pack(null, '1.2.0');
        $ask = $this->upload($api, $legacy)->assertOk()->assertJsonPath('data.reset_fields', ['shape'])->json('data');
        $confirm = ['confirmation' => $ask['confirmation']];
        $this->upload($api, $legacy, $confirm)->assertStatus(409);
        $this->upload($api, $legacy, ['accept_resets' => '1'])->assertStatus(409);
        $this->upload($api, $legacy, $confirm + ['accept_resets' => '1'])->assertOk()
            ->assertJsonPath('data.version', '1.2.0')->assertJsonPath('data.settings', $base);
        $this->assertSame($base, $this->library()['settings']['aurora']);
        $this->assertNotSame($reply['revision'], $this->target()['revision']);
        $again = $this->pack($dynamic, '1.3.0');
        $ask = $service->uploadZip($again);
        $this->assertSame([], $ask['reset_fields']);
        $service->uploadZip($again, $ask['confirmation']);
        $this->getJson($api)->assertJsonPath('data.themes.1.settings.custom.shape', 'inherit');
    }

    public function test_migration_checks_old_schema_before_new_ones_and_never_revives_invalid_values(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $old = [
            ['field_name' => 'theme_color', 'select_options' => ['default' => 'Auto', 'blue' => 'Blue']],
            $this->field('width', 'sidebar.width', ['220px' => 'Compact']),
            $this->field(), ['default_value' => '8px'] + $this->field('space', 'menu.padding', ['8px' => 'M']),
        ];
        $service->uploadZip($this->pack($old));
        $library = $this->library();
        $library['settings']['aurora'] = $this->values(['width' => '280px', 'shape' => '8px', 'space' => 'inherit'], 'green');
        $raw = json_encode($library, JSON_THROW_ON_ERROR);
        DB::table('v2_settings')->where('name', 'admin_appearance')->update(['value' => $raw]);
        $this->getJson($api)->assertJsonPath('data.themes.1.settings.theme_color', 'default')
            ->assertJsonPath('data.themes.1.settings.custom.width', 'inherit')
            ->assertJsonPath('data.themes.1.settings.custom.shape', '8px');
        $this->assertSame($library, $this->library());
        $new = [
            ['field_name' => 'theme_color'],
            $this->field('width', 'sidebar.width', ['280px' => 'Wide']),
            ['default_value' => '8px', 'label' => 'Updated'] + $this->field(), $old[3],
        ];
        $zip = $this->pack($new, '1.1.0');
        $review = $service->uploadZip($zip);
        $this->assertSame([], $review['reset_fields']);
        $this->assertTrue($service->uploadZip($zip, $review['confirmation']));
        $this->assertSame($this->values(['space' => 'inherit']), $this->library()['settings']['aurora']);
        $stored = $this->values(['width' => '280px'], 'blue');
        $stored['custom'] = 'broken';
        $library = $this->library();
        $library['settings']['aurora'] = $stored;
        DB::table('v2_settings')->where('name', 'admin_appearance')->update(['value' => json_encode($library)]);
        $this->getJson($api)->assertJsonPath('data.themes.1.settings.theme_color', 'blue')
            ->assertJsonPath('data.themes.1.settings.custom.width', 'inherit')
            ->assertJsonPath('data.themes.1.settings.custom.shape', '8px');
        $this->assertSame($library, $this->library());
    }

    public function test_reset_list_tracks_old_order_and_is_bound_to_the_upload_and_target_state(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $old = [
            $this->field(), ['field_name' => 'background_url'], ['field_name' => 'theme_color'],
            $this->field('width', 'sidebar.width', ['220px' => 'Small']),
        ];
        $service->uploadZip($this->pack($old));
        $new = [
            ['field_name' => 'theme_color', 'select_options' => ['default' => 'Auto', 'green' => 'Green']],
            $this->field('shape', 'menu.radius'), $this->field('width', 'sidebar.width', ['280px' => 'Wide']),
        ];
        $zip = $this->pack($new, '1.2.0');
        $values = $this->values(['shape' => '8px', 'width' => '220px'], 'blue', 'https://example.test/bg');
        $this->postJson("$api/settings", $this->target() + ['settings' => $values])->assertOk();
        $before = $this->library();
        $review = $this->upload($api, $zip)->assertOk()->assertJsonPath('data.reset_fields',
            ['shape', 'background_url', 'theme_color', 'width'])->json('data');
        $this->assertStringNotContainsString('example.test', json_encode($review));
        $this->assertSame($before, $this->library());
        $confirm = ['confirmation' => $review['confirmation'], 'accept_resets' => '1'];
        $this->upload($api, $this->pack($new, '1.2.0', '[data-xb="card"]{border-radius:9px}'), $confirm)->assertStatus(409);
        $this->upload($api, $zip, $confirm + ['configs' => $new])->assertStatus(422);
        $this->upload($api, $this->pack($new))->assertStatus(409);
        $this->postJson("$api/settings", $this->target() + ['settings' => ['theme_color' => 'green'] + $values])->assertOk();
        $this->upload($api, $zip, $confirm)->assertStatus(409);
        $this->postJson("$api/settings", $this->target() + ['settings' => $values])->assertOk();
        $this->postJson("$api/activate", $this->target())->assertOk();
        $this->upload($api, $zip, $confirm)->assertStatus(409);
        $this->postJson("$api/activate", $this->target('default'))->assertOk();
        $this->postJson("$api/settings", $this->target('default') + [
            'settings' => ['theme_color' => 'green', 'background_url' => ''],
        ])->assertOk();
        $this->upload($api, $zip, $confirm)->assertOk()->assertJsonPath('data', true);
        $this->assertArrayNotHasKey('aurora', $this->library()['settings']);
        $this->assertSame('green', $this->library()['settings']['default']['theme_color']);
    }

    public function test_new_defaults_and_migrated_values_both_produce_installable_css(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $service->uploadZip($this->pack([$this->field()]));
        $this->postJson("$api/activate", $this->target())->assertOk();
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values(['shape' => '20px'])])->assertOk();
        $field = [
            'default_value' => '8px', 'select_options' => ['20px' => 'A', '8px' => 'B', 'inherit' => 'C'],
        ] + $this->field();
        $zip = $this->pack([$field], '1.1.0');
        $review = $service->uploadZip($zip);
        $reply = $service->uploadZip($zip, $review['confirmation']);
        $this->assertStringContainsString('border-radius:20px', $reply['css']);
        $this->assertSame($service->currentAppearance()['css'], $reply['css']);
        $this->getJson($api)->assertJsonPath('data.themes.1.configs.0.select_options', $field['select_options']);
        $this->assertSame('20px', $this->library()['settings']['aurora']['custom']['shape']);
        $this->postJson("$api/activate", $this->target('default'))->assertOk();
        $this->postJson("$api/delete", $this->target())->assertOk();
        $this->assertArrayNotHasKey('settings', $this->library());
        $service->uploadZip($zip);
        $this->assertSame('default', $this->library()['active']);
        $this->getJson($api)->assertJsonPath('data.themes.1.settings.custom.shape', '8px');
    }

    public function test_invalid_containers_in_the_manifest_isolate_only_the_affected_revision(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $service->uploadZip($this->pack([$this->field()]));
        $this->postJson("$api/activate", $this->target())->assertOk();
        $before = $this->library();
        $path = storage_path('theme/.admin-appearances/releases/' . $this->target()['revision'] . '/manifest.json');
        $raw = file_get_contents($path);
        $list = json_decode($raw)->config->configs;
        $bad = json_decode($raw)->config->configs;
        $bad[0]->select_options = ['8px', '20px'];
        foreach ([(object) $list, $bad] as $configs) {
            $manifest = json_decode($raw);
            $manifest->config->configs = $configs;
            file_put_contents($path, json_encode($manifest));
            $this->getJson($api)->assertOk()->assertJsonCount(1, 'data.themes')
                ->assertJsonPath('data.themes.0.id', 'default')->assertJsonPath('data.invalidPackages.0.id', 'aurora');
            $this->assertSame('', $service->currentCss());
            $this->assertSame($before, $this->library());
        }
        file_put_contents($path, $raw);
        $this->assertNotSame('', $service->currentCss());
    }

    public function test_cache_failure_during_update_retains_both_revisions_and_committed_selection(): void
    {
        $api = $this->admin();
        $service = app(AdminAppearanceService::class);
        $service->uploadZip($this->pack([$this->field()]));
        $this->postJson("$api/activate", $this->target())->assertOk();
        $this->postJson("$api/settings", $this->target() + ['settings' => $this->values(['shape' => '20px'])])->assertOk();
        $old = $this->target()['revision'];
        $zip = $this->pack([$this->field()], '1.1.0');
        $ask = $this->upload($api, $zip)->assertOk()->json('data');
        app()->instance(Setting::class, new class extends Setting {
            public function flush(): void
            {
                throw new \RuntimeException('cache temporarily unavailable');
            }
        });
        $this->upload($api, $zip, ['confirmation' => $ask['confirmation']])->assertStatus(503);
        app()->forgetInstance(Setting::class);
        $new = $this->library()['themes']['aurora']['revision'];
        $this->assertNotSame($old, $new);
        foreach ([$old, $new] as $revision) {
            $this->assertFileExists(storage_path("theme/.admin-appearances/releases/$revision/manifest.json"));
        }
        $this->assertSame('20px', $this->library()['settings']['aurora']['custom']['shape']);
        $this->assertStringContainsString('border-radius:20px', $service->currentCss());
    }
}
