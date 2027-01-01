<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A short-lived preflight only. Neither a WS reply nor a timeout writes a
 * binding. The original admin request is submitted separately after consent.
 */
final class NodeMigration
{
    public const WAIT_SECONDS = 3;
    private const TTL = 10; // also allow the confirmed save to reach the panel

    /**
     * Compare the stored configuration, not second-resolution timestamps or
     * counters that change during the very flush we are waiting for.
     */
    public static function editRevision(Server $server): string
    {
        $config = $server->getRawOriginal();
        unset($config['u'], $config['d'], $config['sort'], $config['created_at'], $config['updated_at'],
            $config['last_check_at'], $config['last_push_at']);
        ksort($config);
        return hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
    }

    /** Only an incoming, enabled node needs an active destination. */
    private static function checkTarget(int $target, bool $active, bool $lock): void
    {
        $query = ServerMachine::query()->useWritePdo()->whereKey($target);
        if ($lock) {
            $query->lockForUpdate();
        }
        $machine = $query->first(['id', 'is_active']);
        if (!$machine) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
        if ($active && !$machine->is_active) {
            throw new ApiException(__('node_migration.inactive'), 409);
        }
    }

    private static function key(string $id): string
    {
        return "node_migration:{$id}";
    }

    /** The snapshot includes unchanged and previously unbound rows in a mixed batch. */
    private static function bindings(Request $request): array
    {
        $input = $request->validate([
            'machine_id' => 'present|nullable|integer|min:1',
            'original_bindings' => 'required|array|min:1|max:500',
            'original_bindings.*' => 'nullable|integer|min:1',
            'original_enabled' => 'sometimes|array|min:1|max:500',
            'original_enabled.*' => 'boolean',
            'original_revision' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'migration_id' => ['sometimes', 'string', 'regex:/\A(?:[0-9a-f]{32}|unconfirmed)\z/'],
        ]);
        $sources = [];
        foreach ($input['original_bindings'] as $id => $machine) {
            if (!is_int($id) || $id <= 0) {
                throw new ApiException('无效的节点编号', 422);
            }
            $sources[$id] = $machine === null ? null : (int) $machine;
        }
        ksort($sources);
        return $sources;
    }

    // The same checks run before dispatch and, under row locks, before any write.
    private static function checkBindings(Request $request, iterable $servers, ?array $sources, bool $lock): array
    {
        $target = $request->integer('machine_id') ?: null;
        $enabled = $request->input('original_enabled');
        $revision = $request->input('original_revision');
        $current = [];
        $affected = [];
        $incoming = false;
        $active = $request->boolean('enabled');
        foreach ($servers as $server) {
            $id = (int) $server->id;
            $machine = $server->machine_id ? (int) $server->machine_id : null;
            $current[$id] = $machine;
            if ($enabled !== null && (!isset($enabled[$id]) || (bool) $enabled[$id] !== $server->enabled)) {
                throw new ApiException(__('node_migration.enabled_changed'), 409);
            }
            if ($revision !== null && $revision !== self::editRevision($server)) {
                throw new ApiException(__('node_migration.config_changed'), 409);
            }
            if ($machine !== $target) {
                $incoming = true;
                $active = $active || $server->enabled;
                if ($machine) {
                    $affected[$id] = $machine;
                }
            }
        }
        ksort($current);
        if (($sources !== null && $sources !== $current)
            || ($enabled !== null && count($enabled) !== count($current))
            || ($revision !== null && count($current) !== 1)) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
        if ($incoming && $target) {
            self::checkTarget($target, $active, $lock);
        }
        return $affected;
    }

    // A machine owner key can outlive a disconnected socket. The child lease
    // is removed on disconnect and must still point to that same connection.
    private static function connections(array $affected): array
    {
        $keys = [];
        foreach ($affected as $node => $mid) {
            $keys["machine_ws_owner:{$mid}"] = true;
            $keys["node_ws_alive:{$node}"] = true;
        }
        $leases = Cache::many(array_keys($keys));
        $owners = [];
        foreach ($affected as $node => $mid) {
            $owner = $leases["machine_ws_owner:{$mid}"] ?? null;
            if ($owner && $owner === ($leases["node_ws_alive:{$node}"] ?? null)) {
                $owners[$node] = $owner;
            }
        }
        return $owners;
    }

    public static function prepare(Request $request): array
    {
        $start = microtime(true);
        $sources = self::bindings($request);
        $target = $request->integer('machine_id') ?: null;
        $columns = $request->has('original_revision') ? ['*'] : ['id', 'machine_id', 'enabled'];
        $servers = Server::query()->useWritePdo()->whereKey(array_keys($sources))->get($columns);
        $affected = self::checkBindings($request, $servers, $sources, lock: false);
        if (!$affected) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }

        $id = bin2hex(random_bytes(16));
        $groups = [];
        $owners = self::connections($affected);
        foreach ($servers as $server) {
            if (!$server->enabled) {
                unset($owners[$server->id]);
            } elseif (isset($owners[$server->id])) {
                $groups[$affected[$server->id]][] = (int) $server->id;
            }
        }

        $operation = [
            'admin' => (int) $request->user('sanctum')->id,
            'deadline' => $start + self::WAIT_SECONDS,
            'sources' => $sources, 'target' => $target,
            'affected' => $affected, 'owners' => $owners,
        ];
        if (!Cache::put(self::key($id), $operation, self::TTL)) {
            throw new ApiException('暂时无法确认流量上报', 503);
        }
        foreach ($groups as $mid => $ids) {
            NodeSyncService::pushMachine($mid, 'traffic.flush', ['request_id' => $id, 'node_ids' => $ids]);
        }
        return self::result($id, $operation);
    }

    // Workerman has already checked the local connection and node ownership
    // under node_ws_change. Additionally bind the reply to the original socket.
    public static function acknowledge(int $mid, string $owner, int $node, array $data): void
    {
        $id = $data['request_id'] ?? null;
        $status = $data['status'] ?? null;
        if (!$mid || !is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/', $id)
            || !in_array($status, ['received', 'empty', 'failed'], true)) {
            return;
        }
        $key = self::key($id);
        $op = Cache::get($key);
        if (!$op || microtime(true) >= $op['deadline'] || ($op['affected'][$node] ?? null) !== $mid
            || ($op['owners'][$node] ?? null) !== $owner
            || Cache::get("machine_ws_owner:{$mid}") !== $owner) {
            return;
        }
        // Independent keys prevent two WS workers overwriting one another.
        Cache::add("{$key}:{$node}", $status, self::TTL);
    }

    private static function operation(Request $request, string $id): array
    {
        $operation = Cache::get(self::key($id));
        if (!$operation || $operation['admin'] !== (int) $request->user('sanctum')->id) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
        return $operation;
    }

    public static function status(Request $request, string $id): array
    {
        return self::result($id, self::operation($request, $id));
    }

    private static function result(string $id, array $op): array
    {
        $key = self::key($id);
        $rows = [];
        foreach (array_keys($op['owners']) as $node) {
            $rows[$node] = "{$key}:{$node}";
        }
        $results = $rows ? Cache::many(array_values($rows)) : [];
        $missing = [];
        $pending = false;
        foreach ($op['affected'] as $node => $mid) {
            $status = isset($rows[$node]) ? ($results[$rows[$node]] ?? null) : 'failed';
            if (!in_array($status, ['received', 'empty'], true)) {
                $missing[] = $node;
            }
            $pending = $pending || $status === null;
        }
        $waiting = $pending && microtime(true) < $op['deadline'];
        return ['request_id' => $id, 'state' => $waiting ? 'waiting' : ($missing ? 'unconfirmed' : 'confirmed'),
            'unconfirmed' => $missing];
    }

    /** Called with the selected rows locked, never while waiting for a node. */
    public static function guard(Request $request, iterable $servers, bool $fullEdit = false): void
    {
        // Older clients may echo the read-only edit_revision from getNodes.
        // Only original_revision opts a form into comparing that snapshot.
        $guarded = $request->hasAny(['original_bindings', 'migration_id', 'original_enabled', 'original_revision']);
        if (!$guarded && !$request->has('machine_id')) {
            return;
        }
        $sources = $guarded ? self::bindings($request) : null;
        $affected = self::checkBindings($request, $servers, $sources, lock: true);
        if (!$guarded) {
            return;
        }
        $target = $request->integer('machine_id') ?: null;
        if ($request->has('ids') && count($request->array('ids')) !== count($sources)) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
        if ($fullEdit && !$request->has('original_revision') && reset($sources) !== $target) {
            throw new ApiException(__('node_migration.stale_editor'), 409);
        }
        $id = $request->input('migration_id');
        if (!$affected || $id === 'unconfirmed') {
            return;
        }
        if (!$id) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
        $op = self::operation($request, $id);
        if ($op['sources'] !== $sources || $op['target'] !== $target
            || self::result($id, $op)['state'] !== 'confirmed') {
            throw new ApiException(__('node_migration.conflict'), 409);
        }

        // Do not reuse a receipt across a reconnect or a later A -> B -> A move.
        if (self::connections($op['affected']) !== $op['owners'] || !Cache::forget(self::key($id))) {
            throw new ApiException(__('node_migration.conflict'), 409);
        }
    }
}
