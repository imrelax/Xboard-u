<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;
use Illuminate\Http\Request;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class CaptchaEntryController extends Controller
{
    public function check(Request $request, CaptchaService $captchaService)
    {
        $params = $request->validate(['captcha_pass' => ['required', 'string', 'max:4096']]);
        if (!$captchaService->isScopeEnabled('user_entry')) {
            return $this->success(['valid' => false]);
        }

        try {
            $payload = json_decode(Crypt::decryptString($params['captcha_pass']), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            if (!$exception instanceof DecryptException && !$exception instanceof \JsonException) {
                throw $exception;
            }
            return $this->success(['valid' => false]);
        }

        $valid = is_array($payload)
            && ($payload['scope'] ?? null) === 'user_entry'
            && is_numeric($payload['expires_at'] ?? null)
            && (int) $payload['expires_at'] > time();

        return $this->success(['valid' => $valid]);
    }

    public function verify(Request $request, CaptchaService $captchaService)
    {
        if (!$captchaService->isScopeEnabled('user_entry')) {
            return response()->json(['message' => __('Captcha is not enabled for this scope')], 403);
        }

        [$valid, $error] = $captchaService->verifyForScope($request, 'user_entry');
        if (!$valid) {
            return $this->fail($error);
        }

        $ttlMinutes = $captchaService->entryPassTtl();
        $expiresAt = now()->addMinutes($ttlMinutes)->timestamp;
        $pass = Crypt::encryptString(json_encode([
            'scope' => 'user_entry',
            'expires_at' => $expiresAt,
            'nonce' => Str::random(24),
        ], JSON_THROW_ON_ERROR));

        return $this->success([
            'captcha_pass' => $pass,
            'expires_at' => $expiresAt,
            'expires_in' => $ttlMinutes * 60,
        ]);
    }
}
