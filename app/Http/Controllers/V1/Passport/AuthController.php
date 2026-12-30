<?php

namespace App\Http\Controllers\V1\Passport;

use App\Helpers\ResponseEnum;
use App\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Passport\AuthRegister;
use App\Services\Auth\LoginService;
use App\Services\Auth\LoginLogService;
use App\Services\Auth\LoginTicket;
use Illuminate\Support\Facades\DB;
use App\Services\Auth\MailLinkService;
use App\Services\Auth\RegisterService;
use App\Services\CaptchaService;
use App\Services\AuthService;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    protected MailLinkService $mailLinkService;
    protected RegisterService $registerService;
    protected LoginService $loginService;

    public function __construct(
        MailLinkService $mailLinkService,
        RegisterService $registerService,
        LoginService $loginService
    ) {
        $this->mailLinkService = $mailLinkService;
        $this->registerService = $registerService;
        $this->loginService = $loginService;
    }

    /**
     * 通过邮件链接登录
     */
    public function loginWithMailLink(Request $request)
    {
        if (is_string($email = $request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($email)]);
        }

        $params = $request->validate([
            'email' => 'required|email:strict|max:64',
            'redirect' => 'nullable|string|max:2048'
        ]);

        $adminEntry = $request->is('api/v2/passport/auth/loginWithMailLink');
        $account = $adminEntry ? User::byEmail($params['email'])->first() : null;
        $scope = $adminEntry && (!$account || $account->is_admin) ? 'admin_login' : 'user_login';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        [$success, $result] = $this->mailLinkService->handleMailLink(
            $params['email'],
            $request->input('redirect'),
            $adminEntry ? ($scope === 'admin_login') : null,
            $request->ip()
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success($result);
    }

    /**
     * 用户注册
     */
    public function register(AuthRegister $request)
    {
        [$success, $result] = $this->registerService->register($request);

        if (!$success) {
            return $this->fail($result);
        }

        $authService = new AuthService($result);
        $authData = $authService->generateAuthData();
        app(LoginLogService::class)->record($result, $request, 'register');
        return $this->success($authData);
    }

    /**
     * 用户登录
     */
    public function login(AuthLogin $request)
    {
        $adminEntry = $request->is('api/v2/passport/auth/login');
        $account = $adminEntry ? User::byEmail($request->input('email'))->first() : null;
        $scope = $adminEntry && (!$account || $account->is_admin) ? 'admin_login' : 'user_login';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
        if (!$captchaValid) {
            app(LoginLogService::class)->recordFailure($request, 'password', 'captcha_failed', $account);
            return $this->fail($captchaError);
        }

        $email = $request->input('email');
        $password = $request->input('password');

        $attempt = $this->loginService->login($email, $password);
        [$success, $result] = $attempt;

        if (!$success) {
            app(LoginLogService::class)->recordFailure($request, 'password', $attempt[2] ?? 'invalid_credentials', $attempt[3] ?? $account);
            return $this->fail($result);
        }

        // Recheck the authenticated credential under the same user row lock used by password reset.
        // A password change, ban or role change must not be followed by a new session from a stale login.
        $authData = DB::transaction(function () use ($result, $scope, $adminEntry) {
            $fresh = User::whereKey($result->id)->lockForUpdate()->first();
            if (!$fresh || $fresh->banned
                || $fresh->email !== $result->email
                || $fresh->getAuthPassword() !== $result->getAuthPassword()
                || $fresh->password_algo !== $result->password_algo
                || $fresh->password_salt !== $result->password_salt
                || (bool) $fresh->is_admin !== (bool) $result->is_admin
                || (bool) $fresh->is_staff !== (bool) $result->is_staff
                || ($adminEntry && (bool) $fresh->is_admin !== ($scope === 'admin_login'))) {
                return null;
            }
            return (new AuthService($fresh))->generateAuthData($scope === 'admin_login' && app(CaptchaService::class)->isScopeEnabled('admin_login'));
        });
        if (!$authData) {
            app(LoginLogService::class)->recordFailure($request, 'password', 'account_changed', $result);
            return $this->fail([403, __('Forbidden')]);
        }
        app(LoginLogService::class)->record($result, $request, 'password');
        return $this->success($authData);
    }

    /**
     * 通过token登录
     */
    public function token2Login(Request $request)
    {
        $request->validate(['token' => 'nullable|string', 'verify' => 'nullable|string', 'redirect' => 'nullable|string|max:2048']);
        // 处理直接通过token重定向
        if ($token = $request->input('token')) {
            $redirect = LoginTicket::loginPath($token, $request->input('redirect'));

            return redirect()->to(
                admin_setting('app_url')
                ? admin_setting('app_url') . $redirect
                : url($redirect)
            );
        }

        // 处理通过验证码登录
        if ($verify = $request->input('verify')) {
            $adminEntry = $request->is('api/v2/passport/auth/token2Login');
            $account = $adminEntry ? LoginTicket::userForChallenge($verify) : null;
            $scope = $adminEntry && (!$account || $account->is_admin) ? 'admin_login' : 'user_login';
            [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
            if (!$captchaValid) {
                if ($account) app(LoginLogService::class)->recordFailure($request, 'email_link', 'captcha_failed', $account);
                return $this->fail($captchaError);
            }

            $user = null;
            $loginMethod = 'email_link';
            $session = DB::transaction(function () use ($verify, $adminEntry, $scope, &$user, &$loginMethod) {
                $ticket = LoginTicket::consumeTicket($verify);
                $user = $ticket['user'] ?? null;
                $loginMethod = $ticket['method'] ?? 'email_link';
                if (!$user || ($adminEntry && (bool) $user->is_admin !== ($scope === 'admin_login'))) {
                    return null;
                }
                return (new AuthService($user))->generateAuthData($scope === 'admin_login' && app(CaptchaService::class)->isScopeEnabled('admin_login'));
            });
            if (!$session) {
                if ($user || $account) app(LoginLogService::class)->recordFailure($request, $loginMethod, 'ticket_invalid', $user ?? $account);
                return response()->json([
                    'message' => __('Token error')
                ], 400);
            }

            app(LoginLogService::class)->record($user, $request, $loginMethod);

            return response()->json(['data' => $session]);
        }

        return response()->json([
            'message' => __('Invalid request')
        ], 400);
    }

    /**
     * 获取快速登录URL
     */
    public function getQuickLoginUrl(Request $request)
    {
        $request->validate(['redirect' => 'nullable|string|max:2048']);
        $authorization = $request->input('auth_data') ?? $request->header('authorization');

        if (!is_string($authorization) || $authorization === '') {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED
            ], 401);
        }

        $user = AuthService::findUserByBearerToken($authorization);

        if (!$user) {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED_EXPIRED
            ], 401);
        }

        $url = $this->loginService->generateQuickLoginUrl($user, $request->input('redirect'));
        return $this->success($url);
    }

    /**
     * 忘记密码处理
     */
    public function forget(AuthForget $request)
    {
        [$success, $result] = $this->loginService->resetPassword(
            $request->input('email'),
            $request->input('email_code'),
            $request->input('password')
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success(true);
    }
}
