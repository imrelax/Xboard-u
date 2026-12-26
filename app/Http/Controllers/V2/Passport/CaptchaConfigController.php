<?php

namespace App\Http\Controllers\V2\Passport;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;

class CaptchaConfigController extends Controller
{
    public function fetch(CaptchaService $captchaService)
    {
        return $this->success([
            'enabled' => $captchaService->isScopeEnabled('admin_login'),
            'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
            'recaptcha_site_key' => admin_setting('recaptcha_site_key'),
            'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key'),
            'recaptcha_v3_score_threshold' => (float) admin_setting('recaptcha_v3_score_threshold', 0.5),
            'turnstile_site_key' => admin_setting('turnstile_site_key'),
        ]);
    }
}
