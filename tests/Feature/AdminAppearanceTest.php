<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminAppearanceService;
use App\Support\Setting;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminAppearanceTest extends TestCase
{
    use RefreshDatabase, BuildsAppearancePackages;

    private string $api;
    private string $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateStorage();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        $this->entry = '/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $this->api = '/api/v2' . $this->entry . '/theme/appearance';
    }

    private function login(bool $admin = true, bool $banned = false): void
    {
        $user = User::create([
            'email' => uniqid() . '@example.test', 'password' => 'test',
            'uuid' => Helper::guid(true), 'token' => Helper::guid(),
            'is_admin' => $admin, 'banned' => $banned,
        ]);
        $this->actingAs($user, 'sanctum');
    }

    private function library(): ?string
    {
        return DB::table('v2_settings')->where('name', 'admin_appearance')->value('value');
    }

    private function seedLibrary(string $raw): void
    {
        DB::table('v2_settings')->updateOrInsert(['name' => 'admin_appearance'], ['value' => $raw]);
        app(Setting::class)->flush();
    }

    private function uploadFile(string $name, string $bytes, array $params = [])
    {
        return $this->post($this->api . '/upload', $params + [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function selectTheme(string $id, string $action = 'activate')
    {
        $card = collect($this->getJson($this->api)->assertOk()->json('data.themes'))->firstWhere('id', '===', $id);
        return $this->postJson($this->api . '/' . $action, array_intersect_key($card, array_flip(['id', 'expected', 'revision'])));
    }

    public function test_admin_routes_require_an_active_admin(): void
    {
        foreach ([null, false, true] as $banned) {
            if (isset($banned)) {
                $this->login($banned, $banned);
            }
            $this->getJson($this->api)->assertForbidden();
            foreach (['activate', 'delete', 'upload', 'settings'] as $op) {
                $this->postJson($this->api . '/' . $op, ['id' => 'default'])->assertForbidden();
            }
        }
        $this->assertNull($this->library());
    }

    private function configure(array $target, string $color = 'default', string $url = '')
    {
        return $this->postJson($this->api . '/settings', $target + [
            'settings' => ['theme_color' => $color, 'background_url' => $url],
        ]);
    }

    public function test_builtin_settings_are_isolated_from_user_themes_and_recovery(): void
    {
        $this->login();
        $meta = json_decode(file_get_contents(base_path('theme/Xboard/config.json')), true);
        $this->getJson($this->api)->assertOk()->assertJsonPath('data.themes.0.name', $meta['name'])
            ->assertJsonPath('data.themes.0.version', $meta['version'])
            ->assertJsonPath('data.themes.0.settings.theme_color', 'default')
            ->assertJsonPath('data.themes.0.settings.background_url', '');
        admin_setting(['theme_xboard' => ['theme_color' => 'black', 'background_url' => 'https://user.example/test.jpg']]);
        $site = admin_setting('theme_xboard');
        $url = 'https://static.example.org/wall.webp?v=2&size=large';
        $stale = $this->target('default');
        $this->configure($stale, 'green', $url)->assertOk()->assertJsonPath('data.active', 'default')
            ->assertJsonPath('data.settings.theme_color', 'green')->assertJsonPath('data.settings.background_url', $url);
        $saved = $this->library();
        $this->assertNotSame($stale['expected'], $this->target('default')['expected']);
        $this->configure($stale, 'purple')->assertStatus(409);
        $this->assertSame($saved, $this->library());
        $this->get($this->entry)->assertOk()->assertSee('static.example.org', false)->assertDontSee('user.example');
        $this->get($this->entry . '?appearance=default')->assertOk()->assertDontSee('static.example.org')
            ->assertSee('data-temporary-default', false);
        $this->assertSame($site, admin_setting('theme_xboard'));
        $this->assertSame($saved, $this->library());
        $audit = DB::table('v2_admin_audit_log')->where('action', 'theme_appearance.settings')->first();
        $this->assertStringNotContainsString('wall.webp', $audit->request_data);
        $this->configure($this->target('default'))->assertOk()->assertJsonPath('data.settings.background_url', '');
        $this->assertObjectNotHasProperty('settings', json_decode($this->library()));
        $this->get($this->entry)->assertDontSee('static.example.org');
    }

    public function test_zip_settings_follow_activation_and_upgrade_but_not_reinstallation(): void
    {
        $this->login();
        $this->uploadFile('first.zip', $this->package())->assertOk();
        $original = $this->target('aurora');
        $url = 'https://images.example.org/night.jpg';
        $this->configure($original, 'blue', $url)->assertOk()->assertJsonPath('data', true);
        $this->get($this->entry)->assertDontSee('images.example.org');
        $this->postJson($this->api . '/activate', $original)->assertStatus(409);
        $this->selectTheme('aurora')->assertOk()->assertJsonPath('data.settings.background_url', $url);
        $active = $this->target('aurora');
        $next = $this->package('1.0.1');
        $review = $this->confirmation($next);
        $this->configure($active, 'orange', $url)->assertOk()->assertJsonPath('data.revision', $active['revision']);
        $this->uploadFile('upgrade.zip', $next, $review)->assertStatus(409);
        $this->uploadFile('upgrade.zip', $next, $this->confirmation($next))->assertOk()
            ->assertJsonPath('data.settings.theme_color', 'orange')->assertJsonPath('data.settings.background_url', $url);
        $this->configure($active, 'blue')->assertStatus(409);
        $this->assertNotSame($active['revision'], $this->target('aurora')['revision']);
        $this->get($this->entry)->assertSee('images.example.org', false);
        $this->selectTheme('default')->assertOk()->assertJsonPath('data.settings.background_url', '');
        $this->selectTheme('aurora', 'delete')->assertOk();
        $this->uploadFile('second.zip', $next)->assertOk();
        $this->selectTheme('aurora')->assertOk()->assertJsonPath('data.settings.theme_color', 'default')
            ->assertJsonPath('data.settings.background_url', '');
    }

    public function test_json_settings_support_numeric_ids_and_never_touch_the_package(): void
    {
        $this->login();
        $this->uploadFile('a.json', json_encode($this->colorTheme('0')))->assertOk();
        $before = json_decode($this->library())->themes;
        $this->configure($this->target('0'), 'darkblue')->assertOk()->assertJsonPath('data', true);
        $this->assertEquals($before, json_decode($this->library())->themes);
        $this->assertIsObject(json_decode($this->library())->settings);
        $this->selectTheme('0')->assertOk()->assertJsonPath('data.settings.theme_color', 'darkblue');
        $this->configure($this->target('default'), 'purple')->assertOk()->assertJsonPath('data', true);
        $this->assertSame('darkblue', app(AdminAppearanceService::class)->currentAppearance()['settings']['theme_color']);
        $this->selectTheme('default')->assertJsonPath('data.settings.theme_color', 'purple');
        $this->selectTheme('0', 'delete')->assertOk();
        $this->assertSame(['default'], array_keys((array) json_decode($this->library())->settings));
    }

    public function test_settings_reject_other_fields_or_invalid_links_without_changing_the_theme(): void
    {
        $this->login();
        $card = $this->target('default');
        $this->configure($card, 'invalid')->assertStatus(422);
        foreach (['http://example.org/image.jpg', 'https://name:pass@example.org/a', 'not an image URL', 'data:image/png;base64,invalid'] as $url) {
            $this->configure($card, 'green', $url)->assertStatus(422);
        }
        $this->postJson($this->api . '/settings', $card + ['settings' => [
            'theme_color' => 'default', 'background_url' => '', 'custom_html' => 'unused',
        ]])->assertStatus(422);
        $this->postJson($this->api . '/settings', $card + ['settings' => ['theme_color' => 'default']])->assertStatus(422);
        $this->assertNull($this->library());
        $this->seedLibrary('{"active":"default","themes":{},"settings":{"default":{"theme_color":"green","background_url":"bad link"}}}');
        $this->getJson($this->api)->assertOk()->assertJsonPath('data.themes.0.settings.background_url', '');
        $this->get($this->entry)->assertOk()->assertDontSee('bad link');
        $this->configure($this->target('default'), 'green')->assertOk();
    }

    public function test_legacy_json_install_login_bypass_switch_and_remove(): void
    {
        $this->get($this->entry)->assertOk()->assertSee('id="xboard-admin-appearance"', false);
        $this->login();
        $this->getJson($this->api)->assertOk()->assertJsonPath('data.active', 'default');
        $this->assertNull($this->library());
        foreach (['purple', 'ocean-blue'] as $name) {
            $raw = file_get_contents(base_path("docs/admin-appearances/$name.json"));
            $id = json_decode($raw)->id;
            $this->uploadFile("$name.json", $raw)->assertOk()->assertJsonPath('data', true);
            $this->getJson($this->api)->assertJsonPath('data.active', 'default');
            $css = $this->selectTheme($id)->assertOk()->assertJsonPath('data.active', $id)->json('data.css');
            $this->assertNotEmpty($css);
            $this->get($this->entry)->assertOk()->assertSee($css, false);
            $snapshot = $this->library();
            $this->get($this->entry . '?appearance=default')->assertSee('data-temporary-default', false)
                ->assertDontSee($css, false);
            $this->assertSame($snapshot, $this->library());
            $this->selectTheme($id, 'delete')->assertStatus(409);
            $this->selectTheme('default')->assertOk()->assertJsonPath('data.css', '');
            $this->selectTheme($id, 'delete')->assertOk();
            $this->assertEquals((object) [], json_decode($this->library())->themes);
        }
    }

    public function test_broken_library_and_invalid_json_never_replace_settings(): void
    {
        $this->login();
        $this->uploadFile('bad.json', '{"schema":2,"id":"abc"}')->assertStatus(422);
        $this->assertNull($this->library());
        $this->seedLibrary('{broken');
        $this->get($this->entry)->assertOk();
        $this->getJson($this->api)->assertStatus(409);
        $this->postJson($this->api . '/activate', ['id' => 'default'])->assertStatus(409);
        $this->assertSame('{broken', $this->library());
    }

    private function target(string $id, bool $damaged = false): array
    {
        $list = $this->getJson($this->api)->assertOk()->json('data');
        $card = collect($list[$damaged ? 'invalidPackages' : 'themes'])->firstWhere('id', '===', $id);
        $this->assertNotNull($card, "Missing card $id");
        return array_intersect_key($card, array_flip(['id', 'revision', 'expected']));
    }

    private function package(string $version = '1.0.0', string $id = 'aurora', bool $picture = true): string
    {
        $files = [
            'config.json' => $this->metadata($id, $version),
            'style.css' => '[data-xb="card"]{border-radius:16px}',
        ];
        if ($picture) {
            $files['style.css'] .= '[data-xb="login"]{background-image:url("assets/p.png")}';
            $files['assets/p.png'] = $this->picture();
        }
        return file_get_contents($this->zip($files));
    }

    private function extended(string $version, array $files, ?array $configs = null): string
    {
        $config = json_decode($this->metadata('aurora', $version), true);
        if ($configs !== null) {
            $config['configs'] = $configs;
        }
        return file_get_contents($this->zip([
            'config.json' => json_encode($config, JSON_THROW_ON_ERROR),
            'style.css' => '[data-xb="card"]{border-radius:16px}',
        ] + $files));
    }

    public function test_only_trusted_targets_can_be_activated_and_settings_never_grant_trust(): void
    {
        $this->login();
        $trust = ['accept_extension' => '1'];
        $bytes = $this->extended('1.0.0', ['theme.js' => 'void "local script";', 'motion.css' => 'body { color: blue }']);
        $this->uploadFile('one.zip', $bytes, $trust)->assertStatus(422);
        $this->uploadFile('one.zip', $bytes)->assertOk()->assertJsonPath('data', true);
        $this->getJson($this->api)->assertJsonPath('data.active', 'default')
            ->assertJsonPath('data.themes.0.extension', 'none')->assertJsonPath('data.themes.1.extension', 'both')
            ->assertDontSee('local script');
        $this->get($this->entry)->assertSee('appearanceExtension: {"id":"default","revision":null,"extension":"none"}', false);
        $this->get($this->entry . '?appearance=default')->assertSee('appearanceExtension: null', false);
        $card = $this->target('aurora');
        $before = $this->library();
        $url = $this->api . '/activate';
        $this->postJson($url, $card)->assertStatus(409);
        foreach ([true, 1, null, '', 'true', '0', ['1']] as $value) {
            $this->postJson($url, $card + ['accept_extension' => $value])->assertStatus(422);
        }
        $this->postJson($url, $this->target('default') + $trust)->assertStatus(422);
        $this->postJson($url, $card + $trust + ['extension' => 'css'])->assertStatus(422);
        $this->postJson($this->api . '/delete', $card + $trust)->assertStatus(422);
        $this->configure($card + $trust)->assertStatus(422);
        $this->assertSame($before, $this->library());
        $this->postJson($url, $card + $trust)->assertOk()->assertJsonPath('data.extension', 'both');
        $this->configure($this->target('aurora'), 'blue')->assertOk()->assertJsonPath('data.extension', 'both');
        $descriptor = ['id' => 'aurora', 'revision' => $card['revision'], 'extension' => 'both'];
        $this->assertSame($descriptor, app(AdminAppearanceService::class)->currentAppearance()['descriptor']);
        $this->get($this->entry)->assertSee('appearanceExtension: ' . json_encode($descriptor), false)
            ->assertDontSee('local script')->assertDontSee('/ext/theme.js', false);
    }

    public function test_preview_is_bound_to_account_content_settings_and_both_extension_types(): void
    {
        $this->login();
        $trust = ['accept_extension' => '1'];
        $this->uploadFile('first.zip', $this->package())->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $card = $this->target('aurora');
        $new = $this->extended('1.0.1', ['theme.js' => 'void 1;']);
        $review = $this->uploadFile('new.zip', $new)->assertOk()
            ->assertJsonPath('data.expected', $card['expected'])->assertJsonPath('data.from_extension', 'none')
            ->assertJsonPath('data.to_extension', 'js')->assertJsonPath('data.active', true)->json('data');
        $confirm = ['confirmation' => $review['confirmation']];
        $before = $this->library();
        $this->uploadFile('new.zip', $new, $confirm)->assertStatus(409);
        $this->uploadFile('new.zip', $new, $confirm + ['accept_extension' => 'yes'])->assertStatus(422);
        $this->uploadFile('new.zip', $new, $confirm + $trust + ['expected' => $card['expected']])->assertStatus(422);
        $other = $this->extended('1.0.1', ['theme.js' => 'void 2;']);
        $this->uploadFile('new.zip', $other, $confirm + $trust)->assertStatus(409);
        $this->login();
        $this->uploadFile('new.zip', $new, $confirm + $trust)->assertStatus(409);
        $this->assertSame($before, $this->library());
        $confirm = $this->confirmation($new);
        $this->configure($card, 'green')->assertOk();
        $this->uploadFile('new.zip', $new, $confirm + $trust)->assertStatus(409);
        $this->uploadFile('renamed.zip', $new, $this->confirmation($new) + $trust)
            ->assertOk()->assertJsonPath('data.extension', 'js')->assertJsonPath('data.settings.theme_color', 'green');
        $this->assertNotSame($card['revision'], $this->target('aurora')['revision']);
        $css = $this->extended('1.0.2', ['motion.css' => 'body { color: green }']);
        $confirm = $this->confirmation($css);
        $this->uploadFile('css.zip', $css, $confirm)->assertStatus(409);
        $this->uploadFile('css.zip', $css, $confirm + $trust)->assertOk()->assertJsonPath('data.extension', 'css');
        $static = $this->package('1.0.3');
        $confirm = $this->confirmation($static);
        $this->uploadFile('static.zip', $static, $confirm + $trust)->assertStatus(422);
        $this->uploadFile('static.zip', $static, $confirm)->assertOk()->assertJsonPath('data.extension', 'none');
    }

    public function test_settings_reset_and_code_trust_must_both_be_confirmed_on_inactive_update(): void
    {
        $this->login();
        $this->uploadFile('one.zip', $this->package())->assertOk();
        $this->configure($this->target('aurora'), 'orange')->assertOk();
        $bytes = $this->extended('1.0.1', ['theme.js' => 'void 0;'], [['field_name' => 'background_url']]);
        $data = $this->uploadFile('new.zip', $bytes)->assertOk()->assertJsonPath('data.reset_fields', ['theme_color'])
            ->assertJsonPath('data.active', false)->json('data');
        $confirm = ['confirmation' => $data['confirmation']];
        $both = ['accept_resets' => '1', 'accept_extension' => '1'];
        $before = $this->library();
        foreach ($both as $key => $value) {
            $this->uploadFile('new.zip', $bytes, $confirm + [$key => $value])->assertStatus(409);
        }
        $this->assertSame($before, $this->library());
        $this->uploadFile('new.zip', $bytes, $confirm + $both)->assertOk()->assertJsonPath('data', true);
        $this->getJson($this->api)->assertJsonPath('data.active', 'default')
            ->assertJsonPath('data.themes.1.settings.theme_color', 'default');
        $this->selectTheme('aurora')->assertStatus(409);
    }

    public function test_install_upgrade_and_retire_zip_through_admin_api(): void
    {
        $this->login();
        $this->uploadFile('one.zip', $this->package('1.9.0'))->assertOk();
        $card = $this->target('aurora');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $card['revision']);
        $url = '/_xb/appearance/' . $card['revision'] . '/';
        $this->get($url . '00')->assertOk();
        $this->get($url . 'preview')->assertNotFound();
        $this->assertSame('', app(AdminAppearanceService::class)->currentCss());
        $this->postJson($this->api . '/activate', ['id' => 'aurora'])->assertStatus(409);
        $this->postJson($this->api . '/activate', $card)->assertOk()
            ->assertJsonPath('data.revision', $card['revision'])->assertJsonPath('data.active', 'aurora');
        $css = app(AdminAppearanceService::class)->currentCss();
        $this->assertStringContainsString($url . '00', $css);
        $this->get($this->entry)->assertSee($css, false);
        $this->get($this->entry . '?appearance=default')->assertDontSee($css, false);
        $this->selectTheme('aurora', 'delete')->assertStatus(409);
        $bytes = $this->package('1.10.0');
        $before = $this->library();
        $ask = $this->uploadFile('new.zip', $bytes)->assertOk()
            ->assertJsonPath('data.requires_confirmation', true)
            ->assertJsonPath('data.from', '1.9.0')->assertJsonPath('data.to', '1.10.0')
            ->assertJsonPath('data.active', true)->assertJsonPath('data.revision', $card['revision'])->json('data');
        $this->assertSame($before, $this->library());
        $this->assertEmpty(glob(storage_path('theme/.admin-appearances/staging/*')));
        $this->assertCount(1, glob(storage_path('theme/.admin-appearances/releases/*')));
        $this->selectTheme('default')->assertOk();
        $before = $this->library();
        $this->uploadFile('new.zip', $bytes, ['confirmation' => $ask['confirmation']])->assertStatus(409);
        foreach (['1.9.0', '1.8.0'] as $version) {
            $this->uploadFile('old.zip', $this->package($version))->assertStatus(409);
        }
        $this->uploadFile('new.zip', $bytes, ['revision' => $card['revision']])->assertStatus(409);
        $this->uploadFile('new.zip', $bytes, ['replace_id' => 'aurora', 'revision' => $card['revision']])->assertStatus(409);
        $update = $this->confirmation($bytes);
        $this->uploadFile('bad.zip', $this->package('1.10.0', 'b'), $update)->assertStatus(409);
        $this->uploadFile('changed.zip', $this->package('1.10.0', picture: false), $update)->assertStatus(409);
        $this->assertSame($before, $this->library());
        $this->uploadFile('new.zip', $bytes, $update)->assertOk()->assertJsonPath('data', true);
        $this->assertNotSame($card['revision'], $this->target('aurora')['revision']);
        $this->get($url . '00')->assertNotFound();
        $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances/releases/' . $card['revision']));
        $this->getJson($this->api)->assertJsonPath('data.active', 'default');
        foreach (['activate', 'delete'] as $action) {
            $this->postJson($this->api . '/' . $action, $card)->assertStatus(409);
        }
        $this->selectTheme('aurora', 'delete')->assertOk();
        $this->uploadFile('same.zip', $this->package('1.0.0', 'aurora', false))->assertOk();
        $this->selectTheme('aurora')->assertOk();
    }

    private function confirmation(string $bytes): array
    {
        $token = $this->uploadFile('new.zip', $bytes)->assertOk()
            ->assertJsonPath('data.requires_confirmation', true)->json('data.confirmation');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        return ['confirmation' => $token];
    }

    public function test_live_update_returns_the_committed_style_and_preserves_recovery(): void
    {
        $this->login();
        $this->uploadFile('first.zip', $this->package())->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $old = $this->target('aurora');
        $next = $this->package('1.0.1');
        $later = $this->package('1.0.2');
        $stale = $this->confirmation($later);
        $reply = $this->uploadFile('same.zip', $next, $this->confirmation($next))->assertOk()
            ->assertJsonPath('data.active', 'aurora')->assertJsonPath('data.version', '1.0.1')->json('data');
        $this->assertNotSame($old['revision'], $reply['revision']);
        $this->assertSame($this->target('aurora')['revision'], $reply['revision']);
        $this->assertSame(app(AdminAppearanceService::class)->currentCss(), $reply['css']);
        $this->assertStringContainsString('/' . $reply['revision'] . '/00', $reply['css']);
        $this->get('/_xb/appearance/' . $old['revision'] . '/00')->assertNotFound();
        $this->get('/_xb/appearance/' . $reply['revision'] . '/00')->assertOk();
        $this->uploadFile('later.zip', $later, $stale)->assertStatus(409);
        $this->selectTheme('aurora', 'delete')->assertStatus(409);
        $this->postJson($this->api . '/activate', $old)->assertStatus(409);
        $this->get($this->entry)->assertSee($reply['css'], false);
        $saved = $this->library();
        $this->get($this->entry . '?appearance=default')->assertDontSee($reply['css'], false)
            ->assertSee('data-temporary-default', false);
        $this->assertSame($saved, $this->library());
        $this->selectTheme('default')->assertOk()->assertJsonPath('data.css', '');
        $pending = $this->confirmation($later);
        $this->selectTheme('aurora', 'delete')->assertOk();
        $this->uploadFile('later.zip', $later, $pending)->assertStatus(409);
        $this->assertEmpty((array) json_decode($this->library())->themes);
    }

    public function test_json_confirmation_tracks_reinstallation_and_original_active_id(): void
    {
        $this->login();
        $json = file_get_contents(base_path('docs/admin-appearances/purple.json'));
        $id = json_decode($json)->id;
        $this->uploadFile('a.json', $json)->assertOk();
        $old = $this->target($id);
        $this->selectTheme($id, 'delete')->assertOk();
        $b = json_decode($json);
        $b->name = 'Replacement';
        $this->uploadFile('b.json', json_encode($b))->assertOk();
        foreach (['activate', 'delete'] as $action) {
            $this->postJson($this->api . '/' . $action, $old)->assertStatus(409);
        }
        $this->uploadFile('other.zip', $this->package())->assertOk();
        $previous = $this->target('aurora');
        $this->selectTheme($id)->assertOk();
        $this->postJson($this->api . '/activate', $previous)->assertStatus(409);
        $this->getJson($this->api)->assertJsonPath('data.active', $id);
    }

    public function test_numeric_ids_are_objects_and_nonempty_arrays_are_corrupt(): void
    {
        $this->login();
        $json = json_decode(file_get_contents(base_path('docs/admin-appearances/purple.json')));
        $this->seedLibrary('{"active":"default","themes":[]}');
        foreach (['0', '1', '001', '123'] as $id) {
            $json->id = $id;
            $this->uploadFile('item.json', json_encode($json))->assertOk();
            $this->selectTheme($id)->assertOk()->assertJsonPath('data.active', $id);
            $this->assertIsObject(json_decode($this->library())->themes);
            $this->uploadFile('item.json', json_encode($json))->assertStatus(409);
        }
        $this->selectTheme('1', 'delete')->assertOk();
        $this->assertSame('001', json_decode($this->library())->themes->{'001'}->id);
        foreach ([
            '{"active":"0","themes":[{"schema":1,"id":"0","name":"zero","light":{"ring":"#001122"}}]}',
            '{"active":{"id":"0"},"themes":{}}',
            '{"active":0,"themes":{}}',
        ] as $invalid) {
            $this->seedLibrary($invalid);
            $this->getJson($this->api)->assertStatus(409);
            $this->uploadFile('item.json', json_encode($json))->assertStatus(409);
            $this->assertSame('', app(AdminAppearanceService::class)->currentCss());
            $this->assertSame($invalid, $this->library());
        }
    }

    public function test_reupload_does_not_revive_a_missing_selection(): void
    {
        $this->login();
        $this->seedLibrary('{"active":"aurora","themes":{}}');
        $json = '{"schema":1,"id":"aurora","name":"A","light":{"ring":"#112233"}}';
        $this->getJson($this->api)->assertJsonPath('data.active', null);
        $this->uploadFile('a.json', $json)->assertStatus(409);
        $this->uploadFile('a.zip', $this->package())->assertStatus(409);
        $this->uploadFile('a.zip', $this->extended('1.0.0', ['theme.js' => 'void 0;']))->assertStatus(409);
        $this->assertDirectoryDoesNotExist(storage_path('theme/.admin-appearances'));
        $this->selectTheme('default')->assertOk();
        $this->uploadFile('a.zip', $this->package())->assertOk();
        $this->assertSame('default', json_decode($this->library())->active);
        $this->selectTheme('aurora', 'delete')->assertOk();
        $this->uploadFile('a.zip', $this->extended('1.0.0', ['theme.js' => 'void 0;']))->assertOk();
        $this->assertSame('default', json_decode($this->library())->active);
    }

    public function test_broken_or_repaired_packages_require_a_fresh_delete_and_safe_order(): void
    {
        $this->login();
        $this->uploadFile('a.zip', $this->package())->assertOk();
        $this->uploadFile('b.zip', $this->package('1.0.0', 'other'))->assertOk();
        $original = $this->target('other');
        $dir = storage_path('theme/.admin-appearances/releases/' . $original['revision']);
        $backup = file_get_contents("$dir/00.webp");
        unlink("$dir/00.webp");
        $broken = $this->target('other', true);
        $this->postJson($this->api . '/delete', $original)->assertStatus(409);
        file_put_contents("$dir/00.webp", $backup);
        $this->postJson($this->api . '/delete', $broken)->assertStatus(409);
        $this->selectTheme('other')->assertOk();
        $this->assertFileDoesNotExist("$dir/preview.webp");
        $this->get('/_xb/appearance/' . $original['revision'] . '/preview')->assertNotFound();
        $this->getJson($this->api)->assertJsonMissingPath('data.themes.1.previewUrl')
            ->assertJsonMissingPath('data.themes.1.light')->assertJsonMissingPath('data.themes.1.dark')
            ->assertJsonPath('data.active', 'other');
        unlink("$dir/00.webp");
        $this->getJson($this->api)->assertJsonPath('data.active', null)
            ->assertJsonPath('data.invalidPackages.0.canDelete', false);
        $this->assertSame('', app(AdminAppearanceService::class)->currentCss());
        $this->selectTheme('default')->assertOk();
        rename($dir, $this->appearanceTemp . '/missing');
        $this->selectTheme('aurora', 'delete')->assertStatus(409);
        $this->postJson($this->api . '/delete', $this->target('other', true))->assertOk();
        $this->selectTheme('aurora', 'delete')->assertOk();
        $this->assertSame('ready', $this->getJson($this->api)->json('data.zipStorage'));
    }

    public function test_missing_storage_preserves_references_and_json_recovery(): void
    {
        $this->login();
        $this->uploadFile('a.zip', $this->package())->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $original = $this->target('aurora');
        $mount = app(\App\Services\AdminAppearance\AppearanceMount::class);
        $mount->mount = '';
        $this->getJson($this->api)->assertJsonPath('data.zipStorage', 'unavailable')
            ->assertJsonPath('data.active', null)->assertJsonPath('data.invalidPackages', []);
        $this->get('/_xb/appearance/' . $original['revision'] . '/00')->assertNotFound();
        $this->assertSame('', app(AdminAppearanceService::class)->currentCss());
        $this->get($this->entry)->assertOk()->assertSee('appearanceExtension: null', false);
        $this->selectTheme('default')->assertOk();
        $this->uploadFile('b.zip', $this->package('1.0.0', 'b'))->assertStatus(409);
        $this->uploadFile('old.json', file_get_contents(base_path('docs/admin-appearances/purple.json')))->assertOk();
        $this->postJson($this->api . '/delete', $original)->assertStatus(409);
        $mount->mount = 'fixture';
        $this->assertSame($original['revision'], $this->target('aurora')['revision']);
    }

    public function test_database_rollback_preserves_the_previous_release(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite local rollback fixture');
        }
        $this->login();
        $this->uploadFile('a.zip', $this->package())->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $card = $this->target('aurora');
        $before = $this->library();
        DB::statement("CREATE TRIGGER test_appearance BEFORE UPDATE OF value ON v2_settings
            WHEN OLD.name = 'admin_appearance' BEGIN SELECT RAISE(ABORT, 'test rollback'); END");
        try {
            $next = $this->package('1.0.1');
            $this->uploadFile('new.zip', $next, $this->confirmation($next))->assertServerError();
        } finally {
            DB::statement('DROP TRIGGER test_appearance');
        }
        $this->assertSame($before, $this->library());
        $this->assertSame([$card['revision']], array_map('basename', glob(storage_path('theme/.admin-appearances/releases/*'))));
        $this->assertEmpty(glob(storage_path('theme/.admin-appearances/staging/*')));
        $this->get('/_xb/appearance/' . $card['revision'] . '/00')->assertOk();
    }

    private function colorTheme(string $id, string $description = ''): array
    {
        return ['schema' => 1, 'id' => $id, 'name' => 'Blue', 'description' => $description, 'light' => ['primary' => '#123456']];
    }

    public function test_shared_capacity_reserves_the_longest_id_and_allows_in_place_updates(): void
    {
        $this->login();
        $this->uploadFile('theme.zip', $this->package(picture: false))->assertOk();
        for ($i = 0; $i < 9; $i++) {
            $this->uploadFile('blue.json', json_encode($this->colorTheme((string) $i)))->assertOk();
        }
        $next = $this->package('1.0.1', picture: false);
        $this->uploadFile('upgrade.zip', $next, $this->confirmation($next))->assertOk();
        $this->uploadFile('extra.json', json_encode($this->colorTheme('extra')))->assertStatus(422);
        $this->assertCount(10, (array) json_decode($this->library())->themes);

        $long = 'long-theme-name';
        $lib = ['active' => '1', 'themes' => ['1' => $this->colorTheme('1'), $long => $this->colorTheme($long)]];
        $extra = $this->colorTheme('blue');
        $bytes = strlen(json_encode(['active' => $long, 'themes' => $lib['themes'] + ['blue' => $extra]]));
        $lib['themes'][$long]['description'] = str_repeat('a', 16000);
        $lib['themes']['1']['description'] = str_repeat('b', 32768 - 16000 - $bytes);
        $this->seedLibrary(json_encode($lib));
        $this->uploadFile('blue.json', json_encode($this->colorTheme('blue', 'x')))->assertStatus(422);
        $this->assertSame(json_encode($lib), $this->library());
        $this->uploadFile('blue.json', json_encode($extra))->assertOk();
        $this->selectTheme($long)->assertOk();
        $this->assertSame(32768, strlen($this->library()));
        $this->selectTheme('default')->assertOk();
    }

    public function test_file_transport_errors_and_audit_preserve_string_ids_only(): void
    {
        $this->login();
        $error = new UploadedFile('', 'theme.zip', 'application/zip', UPLOAD_ERR_INI_SIZE, true);
        $this->post($this->api . '/upload', ['file' => $error], ['Accept' => 'application/json'])->assertStatus(413);
        $this->assertNull($this->library());
        foreach (['001', '1'] as $id) {
            $this->uploadFile('blue.json', json_encode($this->colorTheme($id)))->assertOk();
            $this->selectTheme($id)->assertOk();
            $raw = DB::table('v2_admin_audit_log')->where('action', 'theme_appearance.activate')
                ->orderByDesc('id')->value('request_data');
            $this->assertSame($id, json_decode($raw, true)['id']);
            $this->assertStringNotContainsString('#123456', $raw);
        }
    }

    public function test_lock_contention_is_not_retried_or_bypassed(): void
    {
        $this->login();
        $lock = Cache::store('redis')->lock('admin_appearance:write', 10);
        $this->assertTrue($lock->get());
        try {
            $this->uploadFile('one.zip', $this->package())->assertStatus(423);
            $this->assertTrue($lock->isOwnedByCurrentProcess());
            $this->assertNull($this->library());
            $this->assertSame([], glob(storage_path('theme/.admin-appearances/staging/*')));
        } finally {
            $lock->release();
        }
        $this->uploadFile('one.zip', $this->package())->assertOk();
    }

    public function test_failed_cache_flush_keeps_newly_committed_files_for_reconciliation(): void
    {
        $this->login();
        $this->getJson($this->api)->assertOk();
        app()->instance(Setting::class, new class extends Setting {
            public function flush(): void
            {
                throw new \RuntimeException('cache temporarily unavailable');
            }
        });
        $this->uploadFile('one.zip', $this->package())->assertStatus(503);
        app()->forgetInstance(Setting::class);
        $card = $this->target('aurora');
        $this->assertSame($card['revision'], json_decode($this->library())->themes->aurora->revision);
        $this->get('/_xb/appearance/' . $card['revision'] . '/00')->assertOk();
        $this->selectTheme('aurora')->assertOk();
    }

    private function buildAurora(bool $fixtures = false): string
    {
        $directory = $this->appearanceTemp . ($fixtures ? '/fixtures' : '/release');
        (new Process([
            PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3', '-B',
            base_path('docs/admin-appearances/build.py'),
            $fixtures ? '--test-fixtures' : '--output', $directory,
        ]))->mustRun();

        return $directory;
    }

    public function test_aurora_release_contains_only_the_current_reproducible_package(): void
    {
        $name = 'aurora-1.4.0.zip';
        $published = base_path('docs/admin-appearances/packages');
        $digest = hash_file('sha256', "$published/$name");
        foreach ([$published, $this->buildAurora()] as $directory) {
            $this->assertEqualsCanonicalizing(['SHA256SUMS', $name], array_values(array_diff(scandir($directory), ['.', '..'])));
            $this->assertSame(["$digest  $name"], file("$directory/SHA256SUMS", FILE_IGNORE_NEW_LINES));
            $this->assertSame($digest, hash_file('sha256', "$directory/$name"));
        }
    }

    public function test_aurora_static_upgrade_fixtures_match_their_sources_and_original_packages(): void
    {
        $fixtures = $this->buildAurora(fixtures: true);
        $base = base_path('docs/admin-appearances');
        $config = json_decode(file_get_contents($base . '/Aurora/config.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(AdminAppearanceService::COLORS, array_keys($config['light']));
        $this->assertSame(AdminAppearanceService::COLORS, array_keys($config['dark']));
        $overlay = json_decode(file_get_contents("$base/aurora-settings.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(['version', 'configs'], array_keys($overlay));
        $this->assertCount(9, $overlay['configs']);
        $fields = array_column($overlay['configs'], null, 'bind');
        $this->assertSame('0.88', $fields['glass.opacity']['default_value']);
        $this->assertSame(['0.10', '0.25', '0.50', '0.60', '0.70', '0.80', '0.88', '1.00'],
            array_keys($fields['glass.opacity']['select_options']));
        $this->assertSame('10px', $fields['glass.blur']['default_value']);
        $this->assertSame(['none', '6px', '10px', '16px'], array_keys($fields['glass.blur']['select_options']));
        $this->assertSame('aurora', $config['id']);
        $this->assertArrayNotHasKey('configs', $config);
        $this->assertArrayNotHasKey('effects', $config);
        $sums = [
            'aurora-1.0.0.zip' => 'cfa26c4be7e12c7c1ee5a67b8a61e5e71ddae814044c8caa0b05dfa504a04884',
            'aurora-1.2.0.zip' => 'f6c929b1fb01614456da1c8b28d5c810ab4babd9504e1903bdddb2857de6ada4',
            'aurora-1.3.0.zip' => '6dff559b710b772eb8cc19bc6afe9a7d90e7b56e99d5c4ace5ba28045ca443fe',
        ];
        $this->assertSame(array_keys($sums), array_map('basename', glob("$fixtures/*.zip")));
        $manifest = [];
        foreach ($sums as $name => $digest) {
            $this->assertSame($digest, hash_file('sha256', "$fixtures/$name"));
            $manifest[] = "$digest  $name";
        }
        $this->assertSame($manifest, file("$fixtures/SHA256SUMS", FILE_IGNORE_NEW_LINES));

        $this->login();
        foreach ([$config, array_replace($config, $overlay)] as $index => $metadata) {
            $id = $metadata['id'];
            $name = "$id-{$metadata['version']}.zip";
            $file = "$fixtures/$name";
            $this->assertArrayHasKey($name, $sums);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file));
            $this->assertSame(5, $zip->numFiles);
            $this->assertFalse($zip->locateName('Aurora/preview.webp'));
            foreach (['config.json', 'style.css', 'assets/day.webp', 'assets/night.webp', 'assets/login.jpg'] as $path) {
                $bytes = $zip->getFromName("Aurora/$path");
                $src = file_get_contents("$base/Aurora/$path");
                if (in_array($path, ['config.json', 'style.css'], true)) {
                    $src = str_replace("\r\n", "\n", $src);
                }
                if ($path === 'config.json') {
                    $this->assertSame($metadata, json_decode($bytes, true, flags: JSON_THROW_ON_ERROR));
                    if (isset($metadata['configs'])) {
                        continue;
                    }
                }
                $this->assertSame(hash('sha256', $src), hash('sha256', $bytes));
            }
            $zip->close();
            $package = file_get_contents($file);
            if ($index === 0) {
                $this->uploadFile($name, $package)->assertOk();
                $this->getJson($this->api)->assertJsonPath('data.active', 'default');
                $css = $this->selectTheme($id)->assertOk()->json('data.css');
            } else {
                $review = $this->uploadFile($name, $package)->assertOk()->assertJsonPath('data.reset_fields', [])->json('data');
                $css = $this->uploadFile($name, $package, ['confirmation' => $review['confirmation']])
                    ->assertOk()->assertJsonPath('data.version', $metadata['version'])->json('data.css');
            }
            $cards = collect($this->getJson($this->api)->assertOk()->json('data.themes'))->keyBy('id');
            $target = $cards->get($id);
            $this->assertSame($metadata['version'], $target['version']);
            if (isset($metadata['configs'])) {
                $this->assertSame($overlay['configs'], $target['configs']);
            }
            $this->assertStringNotContainsString('--xb-fx-', $css);
            $this->assertSame($css, app(AdminAppearanceService::class)->currentCss());
            $this->assertStringContainsString('--xb-sidebar-width:248px', $css);
            $this->assertStringNotContainsString('animation:', $css);
            if (isset($metadata['configs'])) {
                $this->assertStringContainsString('color-mix(in srgb,rgb(15,34,58) 88%,transparent)', $css);
                $this->assertStringContainsString('backdrop-filter:blur(10px);--xb-heading:transparent;', $css);
            } else {
                $this->assertStringNotContainsString('color-mix(', $css);
                $this->assertStringContainsString('rgba(12,30,52,0.88)', $css);
            }
            foreach (['00', '01', '02'] as $key) {
                $this->get('/_xb/appearance/' . $target['revision'] . '/' . $key)->assertOk()->assertHeader('Content-Type', 'image/webp');
            }
        }
    }

    public function test_aurora_motion_upgrade_keeps_settings_and_serves_only_the_packaged_modules(): void
    {
        $base = base_path('docs/admin-appearances');
        $fixtures = $this->buildAurora(fixtures: true);
        $motion = json_decode(file_get_contents("$base/aurora-motion/config.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('1.3.0', $motion['version']);
        $modules = ['theme.js', 'lib/drops.js', 'lib/flight.js', 'lib/rain.js'];
        $name = "aurora-{$motion['version']}.zip";
        $static = new \ZipArchive();
        $animated = new \ZipArchive();
        $this->assertTrue($static->open("$fixtures/aurora-1.2.0.zip"));
        $this->assertTrue($animated->open("$fixtures/$name"));
        $this->assertSame($static->numFiles + count($modules), $animated->numFiles);
        for ($i = 0; $i < $static->numFiles; ++$i) {
            $path = $static->getNameIndex($i);
            $old = $static->getFromIndex($i);
            $new = $animated->getFromName($path);
            if ($path === 'Aurora/config.json') {
                $this->assertSame(array_replace(json_decode($old, true), $motion), json_decode($new, true));
            } else {
                $this->assertSame(hash('sha256', $old), hash('sha256', $new));
            }
        }
        $static->close();
        $animated->close();

        $this->login();
        $this->uploadFile('aurora.zip', file_get_contents("$fixtures/aurora-1.2.0.zip"))->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $settings = $this->getJson($this->api)->assertOk()->json('data.themes.1.settings');
        $settings['theme_color'] = 'green';
        $settings['custom']['glass_alpha'] = '0.10';
        $settings['custom']['glass_blur'] = 'none';
        $this->postJson($this->api . '/settings', $this->target('aurora') + ['settings' => $settings])->assertOk();

        $package = file_get_contents("$fixtures/$name");
        $review = $this->uploadFile($name, $package)->assertOk()
            ->assertJsonPath('data.from_extension', 'none')->assertJsonPath('data.to_extension', 'js')
            ->assertJsonPath('data.reset_fields', [])->json('data');
        $confirm = ['confirmation' => $review['confirmation']];
        $this->uploadFile($name, $package, $confirm)->assertStatus(409);
        $this->uploadFile($name, $package, $confirm + ['accept_extension' => '1'])
            ->assertOk()->assertJsonPath('data.extension', 'js')->assertJsonPath('data.active', 'aurora');
        $card = $this->getJson($this->api)->assertOk()->json('data.themes.1');
        $this->assertSame($settings, $card['settings']);
        $url = "/_xb/appearance/{$card['revision']}/ext/";
        foreach ($modules as $module) {
            $source = file_get_contents("$base/aurora-motion/$module");
            $this->get($url . $module)->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
                ->assertContent(str_replace("\r\n", "\n", $source));
        }
        foreach (['day', 'night'] as $sky) {
            $this->get($url . "assets/$sky.webp")->assertOk()->assertHeader('Content-Type', 'image/webp');
        }
    }

    #[TestWith(['1.0.0'])]
    #[TestWith(['1.2.0'])]
    public function test_static_aurora_can_upgrade_directly_to_the_published_package(string $version): void
    {
        $this->login();
        $fixtures = $this->buildAurora(fixtures: true);
        $this->uploadFile('old.zip', file_get_contents("$fixtures/aurora-$version.zip"))->assertOk();
        $this->selectTheme('aurora')->assertOk();
        $settings = $this->getJson($this->api)->assertOk()->json('data.themes.1.settings');
        $settings['theme_color'] = 'green';
        if (isset($settings['custom']['glass_alpha'])) {
            $settings['custom']['glass_alpha'] = '0.25';
        }
        $this->postJson("$this->api/settings", $this->target('aurora') + ['settings' => $settings])->assertOk();

        $package = file_get_contents(base_path('docs/admin-appearances/packages/aurora-1.4.0.zip'));
        $review = $this->uploadFile('new.zip', $package)->assertOk()->assertJsonPath('data.reset_fields', [])
            ->assertJsonPath('data.from_extension', 'none')->assertJsonPath('data.to_extension', 'js')->json('data');
        $confirm = ['confirmation' => $review['confirmation']];
        $this->uploadFile('new.zip', $package, $confirm)->assertStatus(409);
        $this->uploadFile('new.zip', $package, $confirm + ['accept_extension' => '1'])->assertOk()
            ->assertJsonPath('data.active', 'aurora')->assertJsonPath('data.version', '1.4.0');
        $this->getJson($this->api)->assertOk()->assertJsonPath('data.themes.1.settings.theme_color', 'green')
            ->assertJsonPath('data.themes.1.settings.custom.glass_alpha', $version === '1.2.0' ? '0.25' : '0.88')
            ->assertJsonPath('data.themes.1.settings.custom.rain_enabled', true);
    }

    public function test_aurora_130_upgrades_in_place_to_five_independent_script_controls(): void
    {
        $this->login();
        $base = base_path('docs/admin-appearances');
        $fixtures = $this->buildAurora(fixtures: true);
        $this->uploadFile('old.zip', file_get_contents("$fixtures/aurora-1.3.0.zip"))->assertOk();
        $trust = ['accept_extension' => '1'];
        $this->postJson("$this->api/activate", $this->target('aurora') + $trust)->assertOk();
        $old = $this->getJson($this->api)->json('data.themes.1');
        $settings = $old['settings'];
        $settings['theme_color'] = 'green';
        $settings['custom']['glass_alpha'] = '0.25';
        $settings['custom']['side_width'] = '280px';
        $this->postJson("$this->api/settings", $this->target('aurora') + ['settings' => $settings])->assertOk();
        $package = file_get_contents("$base/packages/aurora-1.4.0.zip");
        $review = $this->uploadFile('new.zip', $package)->assertOk()
            ->assertJsonPath('data.reset_fields', [])->assertJsonPath('data.from_extension', 'js')
            ->assertJsonPath('data.to_extension', 'js')->json('data');
        $this->uploadFile('new.zip', $package, $trust + ['confirmation' => $review['confirmation']])
            ->assertOk()->assertJsonPath('data.version', '1.4.0')->assertJsonPath('data.active', 'aurora');
        $card = $this->getJson($this->api)->assertOk()->json('data.themes.1');
        $this->assertCount(14, $card['configs']);
        $this->assertSame($old['configs'], array_slice($card['configs'], 0, 9));
        $this->assertNotSame($old['revision'], $card['revision']);
        $defaults = ['rain_enabled' => true, 'flight_enabled' => true,
            'rain_size' => '1.00', 'rain_density' => '1.00', 'rain_speed' => '1.00'];
        $settings['custom'] += $defaults;
        $this->assertSame($settings, $card['settings']);
        $this->assertSame(['theme_color' => 'green', 'background_url' => '', 'script' => $defaults],
            app(AdminAppearanceService::class)->currentAppearance()['settings']);
        foreach (['theme.js', 'lib/rain.js', 'lib/drops.js', 'lib/flight.js'] as $module) {
            $folder = in_array($module, ['theme.js', 'lib/rain.js'], true) ? 'aurora-controls' : 'aurora-motion';
            $source = file_get_contents("$base/$folder/$module");
            $this->get("/_xb/appearance/{$card['revision']}/ext/$module")->assertOk()
                ->assertContent(str_replace("\r\n", "\n", $source));
        }
    }
}
