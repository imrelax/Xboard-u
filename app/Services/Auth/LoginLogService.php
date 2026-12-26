<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserLoginLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LoginLogService
{
    public function record(User $user, Request $request, string $loginMethod): void
    {
        try {
            $this->writeRecord($user, $request, $loginMethod);
        } catch (\Throwable $exception) {
            // A logging failure must not turn an already-issued login token into an apparent login failure.
            Log::warning('Unable to persist successful user login history.', [
                'user_id' => $user->id,
                'exception' => get_class($exception),
            ]);
        }
    }

    private function writeRecord(User $user, Request $request, string $loginMethod): void
    {
        $requestedClientType = $request->input('client_type');
        $clientType = strtolower(is_string($requestedClientType) && $requestedClientType !== ''
            ? $requestedClientType
            : (string) ($request->header('X-Xboard-Client-Type') ?: $request->header('X-Client-Type')));
        if (!in_array($clientType, ['web', 'app'], true)) {
            $userAgent = (string) $request->userAgent();
            $clientType = preg_match('/Mozilla\//i', $userAgent) ? 'web' : 'app';
        }

        UserLoginLog::create([
            'user_id' => $user->id,
            'login_method' => $loginMethod,
            'client_type' => $clientType,
            'app_name' => $this->headerValue($request, 'X-Xboard-App-Name', 100),
            'app_version' => $this->headerValue($request, 'X-Xboard-App-Version', 50),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            'login_at' => time(),
        ]);

        // Keep only the most recent 20 records and enforce the 180-day retention window.
        $cutoff = time() - 180 * 86400;
        UserLoginLog::where('user_id', $user->id)->where('login_at', '<', $cutoff)->delete();
        $recentIds = UserLoginLog::where('user_id', $user->id)
            ->orderByDesc('login_at')->orderByDesc('id')->limit(21)->pluck('id');
        if ($recentIds->count() > 20) {
            $keepIds = $recentIds->slice(0, 20)->values();
            UserLoginLog::where('user_id', $user->id)->whereNotIn('id', $keepIds->all())->delete();
        }
    }

    private function headerValue(Request $request, string $header, int $maxLength): ?string
    {
        $value = trim((string) $request->header($header));
        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }
}
