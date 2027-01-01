<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;

class RequestLog
{
    public function handle($request, Closure $next)
    {
        if ($request->method() !== 'POST') {
            return $next($request);
        }

        $admin = $request->user();
        if (!$admin || !$admin->is_admin) return $next($request);
        $actorId = $admin->getAuthIdentifier();
        if ($actorId === null) {
            // A plugin or synthetic principal may not have a persisted user ID.
            // Audit failure must not replace the actual response or exception.
            \Log::warning('Audit log skipped: administrator has no persisted identifier');
            return $next($request);
        }
        $actorId = (int) $actorId;
        $action = $this->resolveAction($request->path());
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->record($request, $actorId, $action, 'failed');
            throw $e;
        }
        $this->record($request, $actorId, $action, $response->getStatusCode() < 400 ? 'success' : 'failed', $response->isSuccessful());
        return $response;
    }

    private function record($request, int $actorId, string $action, string $outcome, bool $successfulResponse = false): void
    {
        try {
            $data = ['fields' => array_keys($request->all())];
            $id = $request->input('id');
            if (str_starts_with($action, 'theme_appearance.')) {
                $data['fields'] = array_values(array_intersect($data['fields'], ['file', 'id', 'expected', 'confirmation', 'revision', 'settings']));
                if ($successfulResponse && is_string($id) && preg_match('/\A[a-z0-9_-]{1,80}\z/', $id)) {
                    $data['id'] = $id;
                }
            } elseif (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $data['id'] = (int) $id;
            }
            $lifecycle = in_array($action, ['user.update','user.ban','user.unban','user.resetSecret','user.destroy','user.generate'], true);
            $targets = $lifecycle && $outcome === 'success' ? $request->attributes->get('lifecycle_audit_targets', []) : [];
            if ($lifecycle && $outcome === 'success' && $request->attributes->has('lifecycle_audit_changes')) {
                $data['changed_fields'] = $request->attributes->get('lifecycle_audit_changes');
            }
            if ($lifecycle && $outcome === 'success' && $request->attributes->has('lifecycle_audit_counts')) {
                $data['counts'] = $request->attributes->get('lifecycle_audit_counts');
            }
            $operation = (string) \Illuminate\Support\Str::uuid();
            $base = [
                'admin_id' => $actorId,
                'action' => $action,
                'method' => $request->method(),
                'uri' => $request->getPathInfo(),
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
                'operation_id' => $operation,
                'outcome' => $outcome,
            ];
            // Only committed target IDs, never the raw password, email, token or subscription URL.
            if ($targets === []) {
                AdminAuditLog::insert($base + ['target_user_id' => $lifecycle ? ($data['id'] ?? null) : null]);
            } else {
                foreach (array_chunk(array_values(array_unique($targets)), 500) as $chunk) {
                    AdminAuditLog::insert(array_map(fn ($target) => $base + ['target_user_id' => (int) $target], $chunk));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Audit log write failed', ['exception' => $e::class]);
        }
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}

