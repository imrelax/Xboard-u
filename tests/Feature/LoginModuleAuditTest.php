<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\Auth\LoginLogService;
use App\Services\Auth\LoginService;
use App\Services\Auth\LoginTicket;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoginModuleAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, bool $admin = false): User
    {
        return User::withoutEvents(fn () => User::forceCreate([
            'email' => $email, 'password' => password_hash('old-password', PASSWORD_DEFAULT),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'is_admin' => $admin,
        ]));
    }

    private function adminPath(): string
    {
        Sanctum::actingAs($this->user('operator@example.test', true));
        return '/api/v2/' . hash('crc32b', config('app.key'));
    }

    public function test_login_log_filters_email_and_legacy_method_alias(): void
    {
        $path = $this->adminPath();
        $one = $this->user('one@example.test');
        $two = $this->user('two@example.test');
        foreach ([$one, $two] as $user) {
            UserLoginLog::create(['user_id' => $user->id, 'client_type' => 'unknown', 'login_method' => 'quick_login', 'ip' => '2001:db8::1', 'login_at' => time()]);
        }
        $this->postJson($path . '/user/login-log/fetch', ['user_email' => 'ONE@example.test', 'login_method' => 'token', 'client_type' => 'unknown', 'end_date' => date('Y-m-d')])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.user.email', $one->email)->assertJsonPath('data.0.ip', '2001:db8::1');
        $this->postJson($path . '/user/login-log/fetch', ['user_email' => 'absent@example.test'])->assertOk()->assertJsonPath('total', 0);
    }

    public function test_source_detection_and_legacy_user_contract(): void
    {
        $user = $this->user('source@example.test');
        $service = app(LoginLogService::class);
        $service->record($user, Request::create('/', 'POST', ['client_type' => 'invalid'], [], [], ['HTTP_X_XBOARD_CLIENT_TYPE' => 'app', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120.0']), 'password');
        $service->record($user, Request::create('/', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120.0']), 'password');
        $service->record($user, Request::create('/', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'curl/8.0']), 'password');
        $this->assertSame(['app', 'web', 'unknown'], UserLoginLog::where('user_id', $user->id)->orderBy('id')->pluck('client_type')->all());
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/login-log/fetch')->assertOk()->assertJsonPath('data.0.client_type', 'app')->assertJsonPath('data.0.detected_client_type', 'unknown');
    }

    public function test_failed_login_history_is_rate_limited_and_admin_only(): void
    {
        $user = $this->user('failed-history@example.test');
        $service = app(LoginLogService::class);
        $request = Request::create('/', 'POST', ['email' => $user->email, 'password' => 'incorrect-password']);
        $service->record($user, $request, 'password');
        $lastLogin = $user->fresh()->last_login_at;
        $service->recordFailure($request, 'password', 'invalid_credentials', $user);
        $service->recordFailure($request, 'password', 'invalid_credentials', $user);
        $this->assertSame($lastLogin, $user->fresh()->last_login_at);
        $this->assertSame(1, UserLoginLog::where('user_id', $user->id)->where('result', 'failed')->count());

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/login-log/fetch')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonMissingPath('data.0.failure_reason');

        $path = $this->adminPath();
        $this->postJson($path . '/user/login-log/fetch', ['user_id' => $user->id])
            ->assertOk()->assertJsonPath('total', 1);
        $this->postJson($path . '/user/login-log/fetch', ['user_id' => $user->id, 'result' => 'failed'])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.failure_reason', 'invalid_credentials');
        $this->postJson($path . '/user/login-log/fetch', ['user_id' => $user->id, 'result' => 'all'])
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_expired_sessions_are_hidden_and_role_changes_revoke_tokens(): void
    {
        $path = $this->adminPath();
        $user = $this->user('sessions@example.test');
        $user->createToken('valid', ['*'], now()->addDay());
        $user->createToken('expired', ['*'], now()->subDay());
        $this->assertSame(['valid'], array_column((new AuthService($user))->getSessions(), 'name'));
        $this->postJson($path . '/user/update', ['id' => $user->id, 'is_staff' => true])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_replaced_email_link_and_changed_identity_cannot_be_redeemed(): void
    {
        $user = $this->user('ticket@example.test');
        $old = LoginTicket::issue($user, 300);
        $new = LoginTicket::issue($user, 300);
        Cache::put('mail_login_latest:' . $user->id, $new, 300);
        $this->assertNull(DB::transaction(fn () => LoginTicket::consume($old)));
        $user->update(['email' => 'changed@example.test']);
        $this->assertNull(DB::transaction(fn () => LoginTicket::consume($new)));
    }

    public function test_password_login_cannot_issue_a_token_from_a_stale_credential(): void
    {
        $user = $this->user('race@example.test');
        $snapshot = $user->fresh();
        $this->mock(LoginService::class, function ($mock) use ($user, $snapshot) {
            $mock->shouldReceive('login')->once()->andReturnUsing(function () use ($user, $snapshot) {
                $user->update(['password' => password_hash('changed-password', PASSWORD_DEFAULT)]);
                return [true, $snapshot];
            });
        });
        $this->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'old-password'])->assertStatus(403);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_logout_revokes_only_current_token_on_user_and_admin_routes(): void
    {
        foreach ([
            '/api/v1/user/logout' => false,
            '/api/v2/user/logout' => false,
            '/api/v2/'.hash('crc32b', config('app.key')).'/user/logout' => true,
        ] as $path => $admin) {
            \Illuminate\Support\Facades\Auth::forgetGuards();
            $user = $this->user(Str::random(12).'@example.test', $admin);
            $subscription = $user->token;
            $current = (new AuthService($user))->generateAuthData(true);
            $other = (new AuthService($user))->generateAuthData(true);
            $otherToken = \Laravel\Sanctum\PersonalAccessToken::findToken(substr($other['auth_data'], 7));
            UserLoginLog::create(['user_id'=>$user->id, 'client_type'=>'web', 'login_method'=>'password', 'login_at'=>time()]);
            $this->withHeader('Authorization', $current['auth_data'])
                ->postJson($path, ['session_id'=>$otherToken->id])->assertOk()->assertJsonPath('data', true);
            $this->assertNull(AuthService::findUserByBearerToken($current['auth_data']));
            $this->assertNotNull(AuthService::findUserByBearerToken($other['auth_data']));
            $this->assertSame($subscription, $user->fresh()->token);
            $this->assertSame(1, $user->tokens()->count());
            $this->assertSame(1, UserLoginLog::where('user_id', $user->id)->count());
        }
    }

    public function test_password_change_keeps_current_session_and_revokes_other_sessions(): void
    {
        $user = $this->user('password@example.test');
        $current = $user->createToken('current');
        $user->createToken('other');
        $this->withToken($current->plainTextToken)->postJson('/api/v1/user/changePassword', ['old_password' => 'old-password', 'new_password' => 'new-password'])->assertOk();
        $this->assertSame(['current'], $user->tokens()->pluck('name')->all());
        $this->assertTrue(password_verify('new-password', $user->fresh()->password));
    }
}
