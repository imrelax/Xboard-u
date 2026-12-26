<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CaptchaScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::store('redis')->flush();
        Cache::flush();
        Queue::fake();
        Http::fake(['*' => Http::response(['success' => true, 'score' => 0.9])]);
        admin_setting([
            'captcha_type' => 'turnstile',
            'turnstile_secret_key' => 'fixture',
            'turnstile_site_key' => 'site-fixture',
        ]);
    }

    private function user(string $email, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => $email,
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'uuid' => '7f894d8b-0d1c-4612-a901-b1475c06f513',
            'token' => str_repeat('b', 32),
        ]);
    }

    public function test_legacy_defaults_preserve_existing_captcha_behaviour(): void
    {
        $service = app(CaptchaService::class);
        foreach (['user_login', 'user_register', 'password_recovery', 'user_entry', 'admin_login'] as $scope) {
            $this->assertFalse($service->isScopeEnabled($scope));
        }

        admin_setting(['captcha_enable' => 1]);
        $this->assertTrue($service->isScopeEnabled('user_register'));
        $this->assertTrue($service->isScopeEnabled('password_recovery'));
        foreach (['user_login', 'user_entry', 'admin_login'] as $scope) {
            $this->assertFalse($service->isScopeEnabled($scope));
        }
        $this->assertSame([
            'user_login' => false,
            'user_register' => true,
            'password_recovery' => true,
            'user_entry' => false,
        ], $service->getPublicScopes());

        $empty = Request::create('/', 'POST');
        [$valid, $error] = $service->verifyForScope($empty, 'user_login');
        $this->assertTrue($valid);
        $this->assertNull($error);
        [$valid, $error] = $service->verifyForScope($empty, 'user_register');
        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);

        admin_setting(['captcha_enable' => 0, 'captcha_scope_user_login' => 1]);
        $this->assertFalse($service->isScopeEnabled('user_login'));

        admin_setting(['captcha_enable' => 1, 'captcha_scope_user_register' => 0]);
        $this->assertFalse($service->isScopeEnabled('user_register'));
        $this->assertTrue($service->verifyForScope(Request::create('/', 'POST', ['turnstile_token' => 'token']), 'user_login')[0]);

        $this->expectException(\InvalidArgumentException::class);
        $service->isScopeEnabled('unknown');
    }

    public function test_login_and_password_reset_use_their_own_scopes(): void
    {
        $user = $this->user('scope@example.org');
        admin_setting(['captcha_enable' => 1, 'captcha_scope_user_login' => 1]);

        $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'test-password'])
            ->assertStatus(400)
            ->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email, 'password' => 'test-password', 'turnstile_token' => 'token',
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->postJson('/api/v2/passport/auth/login', ['email' => $user->email, 'password' => 'test-password'])
            ->assertOk()->assertJsonPath('status', 'success');

        admin_setting(['captcha_scope_admin_login' => 1]);
        $this->postJson('/api/v2/passport/auth/login', ['email' => $user->email, 'password' => 'test-password'])
            ->assertStatus(400)
            ->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v2/passport/auth/login', [
            'email' => $user->email, 'password' => 'test-password', 'turnstile_token' => 'token',
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->getJson('/api/v2/passport/auth/token2Login?verify=invalid')
            ->assertStatus(400)
            ->assertJsonPath('message', __('Invalid code is incorrect'));

        admin_setting(['captcha_scope_password_recovery' => 1]);
        $this->postJson('/api/v1/passport/auth/forget', [
            'email' => $user->email, 'email_code' => '123456', 'password' => 'new-password',
        ])->assertStatus(400)
            ->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/auth/forget', [
            'email' => $user->email, 'email_code' => '123456', 'password' => 'new-password', 'turnstile_token' => 'token',
        ])->assertStatus(400)
            ->assertJsonMissing(['message' => __('Invalid code is incorrect')]);
    }

    public function test_email_verification_scope_depends_on_purpose(): void
    {
        $user = $this->user('registered@example.org');
        admin_setting([
            'captcha_enable' => 1,
            'captcha_scope_user_register' => 1,
            'captcha_scope_password_recovery' => 0,
        ]);

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'fresh@example.org', 'purpose' => 'register',
        ])->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email, 'purpose' => 'reset',
        ])->assertOk()->assertJsonPath('status', 'success');

        admin_setting(['captcha_scope_user_register' => 0, 'captcha_scope_password_recovery' => 1]);
        Cache::flush();
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'fresh@example.org', 'purpose' => 'register',
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email, 'purpose' => 'reset',
        ])->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email, 'purpose' => 'reset', 'turnstile_token' => 'token',
        ])->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_entry_pass_round_trip_and_validation(): void
    {
        $this->postJson('/api/v1/guest/captcha/entry/verify', ['turnstile_token' => 'token'])->assertStatus(403);
        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => 'whatever'])
            ->assertOk()->assertJsonPath('data.valid', false);

        admin_setting(['captcha_enable' => 1, 'captcha_scope_user_entry' => 1, 'captcha_entry_pass_ttl' => 1]);
        $service = app(CaptchaService::class);
        $this->assertSame(5, $service->entryPassTtl());

        $this->postJson('/api/v1/guest/captcha/entry/verify', [])->assertStatus(400);
        $response = $this->postJson('/api/v1/guest/captcha/entry/verify', ['turnstile_token' => 'token'])
            ->assertOk()->assertJsonPath('status', 'success');
        $pass = $response->json('data.captcha_pass');
        $this->assertSame(300, $response->json('data.expires_in'));
        $this->assertGreaterThan(time(), $response->json('data.expires_at'));

        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => $pass])
            ->assertOk()->assertJsonPath('data.valid', true);
        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => $pass . 'x'])
            ->assertOk()->assertJsonPath('data.valid', false);
        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => 'not-encrypted'])
            ->assertOk()->assertJsonPath('data.valid', false);
        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => Crypt::encryptString(json_encode([
            'scope' => 'user_entry', 'expires_at' => time() - 1,
        ]))])->assertOk()->assertJsonPath('data.valid', false);
        $this->postJson('/api/v1/guest/captcha/entry/check', ['captcha_pass' => Crypt::encryptString(json_encode([
            'scope' => 'user_login', 'expires_at' => time() + 60,
        ]))])->assertOk()->assertJsonPath('data.valid', false);
        $this->postJson('/api/v1/guest/captcha/entry/check', [])->assertStatus(422);

        admin_setting(['captcha_entry_pass_ttl' => 99999]);
        $this->assertSame(10080, $service->entryPassTtl());
        $this->getJson('/api/v1/guest/comm/config')->assertOk()
            ->assertJsonPath('data.captcha_scopes.user_entry', true)
            ->assertJsonPath('data.captcha_entry_pass_ttl', 10080)
            ->assertJsonMissingPath('data.captcha_scopes.admin_login');
    }

    public function test_captcha_config_endpoints_expose_and_save_scopes(): void
    {
        admin_setting(['captcha_enable' => 1, 'captcha_scope_admin_login' => 1, 'captcha_entry_pass_ttl' => 60]);
        $this->getJson('/api/v2/passport/captcha/config')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.captcha_type', 'turnstile')
            ->assertJsonPath('data.turnstile_site_key', 'site-fixture');

        admin_setting(['captcha_scope_admin_login' => 0]);
        $this->getJson('/api/v2/passport/captcha/config')->assertOk()->assertJsonPath('data.enabled', false);

        $admin = $this->user('admin@example.org', [
            'uuid' => '8f894d8b-0d1c-4612-a901-b1475c06f514',
            'token' => str_repeat('c', 32),
            'is_admin' => true,
        ]);
        Sanctum::actingAs($admin);
        $base = '/api/v2/' . hash('crc32b', config('app.key')) . '/config';
        $this->getJson($base . '/fetch')->assertOk()
            ->assertJsonPath('data.safe.captcha_scope_admin_login', false)
            ->assertJsonPath('data.safe.captcha_scope_user_register', true)
            ->assertJsonPath('data.safe.captcha_scope_password_recovery', true)
            ->assertJsonPath('data.safe.captcha_entry_pass_ttl', 60);

        $this->assertArrayNotHasKey('captcha_scope_password_recovery_email', $this->getJson($base . '/fetch')->json('data.safe'));
        $this->assertArrayNotHasKey('captcha_scope_password_recovery_reset', $this->getJson($base . '/fetch')->json('data.safe'));

        $this->postJson($base . '/save', [
            'captcha_scope_user_login' => true,
            'captcha_scope_password_recovery' => false,
            'captcha_scope_admin_login' => true,
            'captcha_entry_pass_ttl' => 30,
        ])->assertOk();
        $this->assertTrue((bool) admin_setting('captcha_scope_user_login'));
        $this->assertFalse((bool) admin_setting('captcha_scope_password_recovery'));
        $this->assertTrue((bool) admin_setting('captcha_scope_admin_login'));
        $this->assertSame(30, (int) admin_setting('captcha_entry_pass_ttl'));

        $this->postJson($base . '/save', ['captcha_entry_pass_ttl' => 4])->assertStatus(422);
        $this->postJson($base . '/save', ['captcha_entry_pass_ttl' => 10081])->assertStatus(422);
    }
}
