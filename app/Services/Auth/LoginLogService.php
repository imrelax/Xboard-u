<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserLoginLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class LoginLogService
{
    public function record(User $user, Request $request, string $loginMethod): void
    {
        try {
            $now = time();
            User::whereKey($user->id)->where(function ($query) use ($now) {
                $query->whereNull('last_login_at')->orWhere('last_login_at', '<', $now);
            })->update(['last_login_at' => $now]);
            $this->writeRecord($user, $request, $loginMethod);
        } catch (\Throwable $exception) {
            // A logging failure must not turn an already-issued login token into an apparent login failure.
            Log::warning('Unable to persist successful user login history.', [
                'user_id' => $user->id,
                'exception' => get_class($exception),
            ]);
        }
    }

    /**
     * Bounded, administrator-only failure history for existing accounts.
     * Never persist submitted credentials, challenge tokens or arbitrary unknown emails.
     */
    public function recordFailure(Request $request, string $loginMethod, string $reason, ?User $user = null): void
    {
        try {
            if (!$user) {
                $email = $request->input('email');
                if (!is_string($email) || $email === '') {
                    return;
                }
                // Bound additional identity lookups during rejected or throttled requests.
                if (!Cache::add('login-failure-lookup:' . hash('sha256', (string) $request->ip()), 1, 5)) {
                    return;
                }
                $user = User::byEmail(User::normalizeEmail($email))->first();
            }
            if (!$user || !Cache::add('login-failure:' . $user->id . ':' . $reason, 1, 60)) {
                return;
            }
            $this->writeRecord($user, $request, $loginMethod, 'failed', $reason);
        } catch (\Throwable $exception) {
            // Failure history is best effort and cannot alter the original authentication response.
        }
    }

    private function writeRecord(User $user, Request $request, string $loginMethod, string $result = 'success', ?string $reason = null): void
    {
        $clientType = $this->detectClientType($request);

        UserLoginLog::create([
            'user_id' => $user->id,
            'login_method' => $loginMethod,
            'client_type' => $clientType,
            'app_name' => $this->headerValue($request, 'X-Xboard-App-Name', 100),
            'app_version' => $this->headerValue($request, 'X-Xboard-App-Version', 50),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            'login_at' => time(),
            'result' => $result,
            'failure_reason' => $reason,
        ]);

        // Keep up to 20 successes and 20 failures separately; failures cannot evict legitimate history.
        $cutoff = time() - 180 * 86400;
        $records = UserLoginLog::where('user_id', $user->id)->where('result', $result);
        (clone $records)->where('login_at', '<', $cutoff)->delete();
        $boundary = (clone $records)
            ->orderByDesc('login_at')->orderByDesc('id')->offset(19)->first(['id', 'login_at']);
        if ($boundary) {
            $records->where(function ($query) use ($boundary) {
                $query->where('login_at', '<', $boundary->login_at)
                    ->orWhere(function ($query) use ($boundary) {
                        $query->where('login_at', $boundary->login_at)->where('id', '<', $boundary->id);
                    });
            })->delete();
        }
    }

    private function detectClientType(Request $request): string
    {
        // These values are client-reported telemetry, never authorization evidence.
        foreach ([$request->input('client_type'), $request->header('X-Xboard-Client-Type'), $request->header('X-Client-Type')] as $candidate) {
            if (is_string($candidate) && in_array($type = strtolower(trim($candidate)), ['web', 'app'], true)) {
                return $type;
            }
        }
        if ($this->headerValue($request, 'X-Xboard-App-Name', 100) !== null) {
            return 'app';
        }
        $ua = (string) $request->userAgent();
        if ($request->header('Sec-Fetch-Mode') || preg_match('/Mozilla\/.*(?:Chrome\/|Safari\/|Firefox\/|Edg\/|Trident\/)/i', $ua)) {
            return 'web';
        }
        if (preg_match('/\b(?:okhttp|CFNetwork|Dart|Dalvik)\//i', $ua)) {
            return 'app';
        }
        return 'unknown';
    }

    private function headerValue(Request $request, string $header, int $maxLength): ?string
    {
        $value = trim((string) $request->header($header));
        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }
}
