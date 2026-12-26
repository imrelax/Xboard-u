<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CaptchaService
{
    public function verify(Request $request): array
    {
        if (!(int) admin_setting('captcha_enable', 0)) {
            return [true, null];
        }

        return $this->verifyEnabledProvider($request);
    }

    public function verifyForScope(Request $request, string $scope): array
    {
        if (!$this->isScopeEnabled($scope)) {
            return [true, null];
        }

        return $this->verifyEnabledProvider($request);
    }

    public function isScopeEnabled(string $scope): bool
    {
        if (!(int) admin_setting('captcha_enable', 0)) {
            return false;
        }

        $setting = match ($scope) {
            'user_login' => 'captcha_scope_user_login',
            'user_register' => 'captcha_scope_user_register',
            'password_recovery_email' => 'captcha_scope_password_recovery_email',
            'password_recovery_reset' => 'captcha_scope_password_recovery_reset',
            'user_entry' => 'captcha_scope_user_entry',
            'admin_login' => 'captcha_scope_admin_login',
            default => throw new \InvalidArgumentException('Unknown captcha scope.'),
        };

        $value = admin_setting($setting, null);
        if ($value !== null) {
            return (bool) $value;
        }

        return in_array($scope, ['user_register', 'password_recovery_email'], true);
    }

    public function entryPassTtl(): int
    {
        return max(5, min(10080, (int) admin_setting('captcha_entry_pass_ttl', 1440)));
    }

    public function getPublicScopes(): array
    {
        return [
            'user_login' => $this->isScopeEnabled('user_login'),
            'user_register' => $this->isScopeEnabled('user_register'),
            'password_recovery_email' => $this->isScopeEnabled('password_recovery_email'),
            'password_recovery_reset' => $this->isScopeEnabled('password_recovery_reset'),
            'user_entry' => $this->isScopeEnabled('user_entry'),
        ];
    }

    private function verifyEnabledProvider(Request $request): array
    {
        $type = admin_setting('captcha_type', 'recaptcha');
        $provider = match ($type) {
            'turnstile' => ['https://challenges.cloudflare.com/turnstile/v0/siteverify', 'turnstile_token', 'turnstile_secret_key'],
            'recaptcha' => ['https://www.google.com/recaptcha/api/siteverify', 'recaptcha_data', 'recaptcha_key'],
            'recaptcha-v3' => ['https://www.google.com/recaptcha/api/siteverify', 'recaptcha_v3_token', 'recaptcha_v3_secret_key'],
            default => null,
        };
        if (!$provider) {
            return [false, [400, __('Invalid captcha type')]];
        }
        [$url, $field, $secret] = $provider;
        $token = $request->input($field);
        $invalid = [false, [400, __('Invalid code is incorrect')]];
        $unavailable = [false, [503, __('Captcha service unavailable. Please try again later.')]];
        if (!is_string($token) || trim($token) === '') {
            return $invalid;
        }
        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(6)->post($url, [
                'secret' => admin_setting($secret), 'response' => $token, 'remoteip' => $request->ip(),
            ]);
        } catch (ConnectionException $e) {
            return $unavailable;
        }
        $result = $response->json();
        if (!$response->successful() || !is_bool($result['success'] ?? null)) {
            return $unavailable;
        }
        if (!$result['success']) {
            $codes = $result['error-codes'] ?? [];
            return is_array($codes) && array_intersect($codes, ['invalid-input-secret', 'missing-input-secret', 'internal-error']) ? $unavailable : $invalid;
        }
        if ($type === 'recaptcha-v3' && (!is_numeric($result['score'] ?? null)
            || $result['score'] < (float) admin_setting('recaptcha_v3_score_threshold', 0.5))) {
            return $invalid;
        }
        return [true, null];
    }
}
