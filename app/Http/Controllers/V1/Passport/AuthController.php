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
        $scope = $request->is('api/v2/passport/auth/loginWithMailLink') ? 'admin_login' : 'user_login';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        if (is_string($email = $request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($email)]);
        }

        $params = $request->validate([
            'email' => 'required|email:strict|max:64',
            'redirect' => 'nullable|string|max:2048'
        ]);

        [$success, $result] = $this->mailLinkService->handleMailLink(
            $params['email'],
            $request->input('redirect')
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
        $scope = $request->is('api/v2/passport/auth/login') ? 'admin_login' : 'user_login';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        $email = $request->input('email');
        $password = $request->input('password');

        [$success, $result] = $this->loginService->login($email, $password);

        if (!$success) {
            return $this->fail($result);
        }

        $authService = new AuthService($result);
        $authData = $authService->generateAuthData();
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
            $scope = $request->is('api/v2/passport/auth/token2Login') ? 'admin_login' : 'user_login';
            [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $scope);
            if (!$captchaValid) {
                return $this->fail($captchaError);
            }

            $user = null;
            $loginMethod = 'email_link';
            $session = DB::transaction(function () use ($verify, &$user, &$loginMethod) {
                $ticket = LoginTicket::consumeTicket($verify);
                $user = $ticket['user'] ?? null;
                $loginMethod = $ticket['method'] ?? 'email_link';
                return $user ? (new AuthService($user))->generateAuthData() : null;
            });
            if (!$session) {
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
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, 'password_recovery_reset');
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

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
