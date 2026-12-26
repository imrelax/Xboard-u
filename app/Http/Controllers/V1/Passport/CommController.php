<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\CaptchaService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CommController extends Controller
{

    public function sendEmailVerify(CommSendEmailVerify $request)
    {
        $inputEmail = $request->input('email');
        $email = User::normalizeEmail($inputEmail);

        $registered = User::byEmail($email)->exists();
        $purpose = $request->input('purpose') ?? ($registered ? 'reset' : 'register');

        $captchaScope = $purpose === 'reset' ? 'password_recovery_email' : 'user_register';
        [$captchaValid, $captchaError] = app(CaptchaService::class)->verifyForScope($request, $captchaScope);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        // Registration and password reset have opposite account existence requirements.
        if ($purpose === 'register' && $registered) {
            return $this->fail([400, __('Email already exists')]);
        }
        if ($purpose === 'reset' && !$registered) {
            return $this->fail([400, __('This email is not registered in the system')]);
        }

        // 检查白名单后缀限制
        if ((int) admin_setting('email_whitelist_enable', 0)) {
            if (!$registered) {
                if (!Helper::emailSuffixVerify($inputEmail, Helper::getEmailSuffix())) {
                    return $this->fail([400, __('Email suffix is not in whitelist')]);
                }
            }
        }

        if (!Cache::add(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email), time(), 60)) {
            return $this->fail([400, __('Email verification code has been sent, please request again later')]);
        }
        $code = random_int(100000, 999999);
        $subject = admin_setting('app_name', 'XBoard') . __('Email verification code');

        SendEmailJob::dispatch([
            'email' => $email,
            'subject' => $subject,
            'template_name' => 'verify',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'code' => $code,
                'url' => admin_setting('app_url')
            ]
        ]);

        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), [
            'code' => $code, 'purpose' => $purpose ?? ($registered ? 'reset' : 'register'),
        ], 300);
        return $this->success(true);
    }

    public function pv(Request $request)
    {
        $inviteCode = InviteCode::where('code', $request->input('invite_code'))->first();
        if ($inviteCode) {
            $inviteCode->pv = $inviteCode->pv + 1;
            $inviteCode->save();
        }

        return $this->success(true);
    }

}
