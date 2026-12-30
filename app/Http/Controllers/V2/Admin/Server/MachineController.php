<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Services\MachineInstallCommand;
use App\Services\NodeSyncService;
use App\Services\NodeVersionService;
use App\Services\ServerService;
use App\Services\TrafficBatchCapability;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MachineController extends Controller
{
    /**
     * 获取机器列表（附带关联节点数）
     */
    public function fetch(Request $request)
    {
        $machines = ServerMachine::withCount('servers')
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->map(function (ServerMachine $machine) {
                return [
                    'id' => $machine->id,
                    'sort' => $machine->sort,
                    'name' => $machine->name,
                    'notes' => $machine->notes,
                    'is_active' => $machine->is_active,
                    'last_seen_at' => $machine->last_seen_at,
                    'load_status' => $machine->load_status,
                    'servers_count' => $machine->servers_count,
                    'created_at' => $machine->created_at,
                    'updated_at' => $machine->updated_at,
                ];
            });

        return $this->success($machines);
    }

    public function latestNodeVersion(NodeVersionService $versions)
    {
        $version = $versions->latestStable();
        return $version === null
            ? $this->fail([503, '暂时无法获取最新正式版'])
            : $this->success(['version' => $version]);
    }

    /**
     * 创建 / 更新机器
     */
    public function save(Request $request)
    {
        $params = $request->validate([
            'id' => 'nullable|integer|exists:v2_server_machine,id',
            'name' => 'required|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        if (!empty($params['id'])) {
            $machine = ServerMachine::find($params['id']);
            $update = ['name' => $params['name']];
            if (array_key_exists('notes', $params)) {
                $update['notes'] = $params['notes'];
            }
            if (array_key_exists('is_active', $params)) {
                $update['is_active'] = $params['is_active'];
            }
            $machine->update($update);
            if ($machine->wasChanged('is_active') && !$machine->is_active) {
                NodeSyncService::notifyMachineCredentialsChanged($machine->id);
            }
            return $this->success(true);
        }

        $machine = ServerMachine::create([
            'name' => $params['name'],
            'notes' => $params['notes'] ?? null,
            'is_active' => $params['is_active'] ?? true,
            'token' => ServerMachine::generateToken(),
            'sort' => (int) (ServerMachine::min('sort') ?? 1) - 1,
        ]);

        return $this->success([
            'id' => $machine->id,
            'token' => $machine->token,
            'install_command' => $this->buildInstallCommand($request, $machine),
        ]);
    }

    /**
     * 保存机器排序
     */
    public function sort(Request $request)
    {
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    ServerMachine::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    /**
     * 重置机器 Token
     */
    public function resetToken(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);
        $token = ServerMachine::generateToken();
        $machine->update(['token' => $token]);
        NodeSyncService::notifyMachineCredentialsChanged($machine->id);

        return $this->success(['token' => $token]);
    }

    public function getToken(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);
        $this->auditTokenAccess($request, $machine, 'server_machine.get_token');

        return $this->success(['token' => $machine->token]);
    }

    /**
     * 获取机器模式一键安装命令
     */
    public function installCommand(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);
        $this->auditTokenAccess($request, $machine, 'server_machine.install_command');

        return $this->success([
            'command' => $this->buildInstallCommand($request, $machine),
        ]);
    }

    /**
     * 删除机器（自动解除关联节点）
     */
    public function drop(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|exists:v2_server_machine,id',
        ]);

        $machine = ServerMachine::find($params['id']);
        $machineId = $machine->id;

        DB::transaction(function () use ($machine, $machineId) {
            // Bulk updates bypass ServerObserver. Retain only the keys we must invalidate.
            $nodes = Server::where('machine_id', $machineId)->lockForUpdate()->pluck('type', 'id');
            Server::where('machine_id', $machineId)->update(['machine_id' => null]);
            $machine->delete();
            DB::afterCommit(function () use ($nodes) {
                foreach ($nodes as $id => $type) {
                    ServerService::forgetLoadStatus($id, $type);
                }
            });
            NodeSyncService::notifyMachineCredentialsChanged($machineId);
        });

        return $this->success(true);
    }

    /**
     * 获取机器下的节点列表
     */
    public function nodes(Request $request)
    {
        $params = $request->validate([
            'machine_id' => 'required|integer|exists:v2_server_machine,id',
            'diagnostics' => 'sometimes|boolean',
        ]);

        $nodes = Server::where('machine_id', $params['machine_id'])
            ->orderBy('sort')
            ->get(['id', 'name', 'type', 'host', 'port', 'show', 'enabled', 'sort']);

        if (!$request->boolean('diagnostics') || $nodes->isEmpty()) {
            return $this->success($nodes);
        }

        // A child may inherit its parent's public status, but these diagnostics belong to the reporting node.
        $keys = $nodes->mapWithKeys(fn (Server $node) => [
            $node->id => CacheKey::get('SERVER_' . strtoupper($node->type) . '_METRICS', $node->id),
        ]);
        $metricsByKey = Cache::many($keys->values()->all());

        $pendingUsage = TrafficBatchCapability::available()
            ? DB::table('v2_traffic_batches as batches')->useWritePdo()
                ->join('v2_traffic_batch_tasks as tasks', 'tasks.receipt_id', '=', 'batches.id')
                ->whereIn('batches.server_id', $nodes->modelKeys())
                ->where('tasks.kind', 'usage')
                ->groupBy('batches.server_id')
                ->selectRaw('batches.server_id, COUNT(*) AS pending, MIN(batches.received_at) AS oldest_received_at')
                ->get()->keyBy('server_id')
            : null;

        foreach ($nodes as $node) {
            $metrics = $metricsByKey[$keys[$node->id]] ?? [];
            $usage = $pendingUsage?->get($node->id);
            $node->setAttribute('diagnostics', [
                'kernel_running' => $metrics['kernel_status'] ?? null,
                'reported_at' => $metrics['updated_at'] ?? null,
                'active_connections' => $metrics['active_connections'] ?? null,
                'node_batches' => $metrics['traffic_batches'] ?? null,
                'panel_usage' => $pendingUsage === null ? null : [
                    'pending' => (int) ($usage->pending ?? 0),
                    'oldest_received_at' => $usage ? (int) $usage->oldest_received_at : null,
                ],
            ]);
        }

        return $this->success($nodes);
    }

    /**
     * 获取机器负载历史
     */
    public function history(Request $request)
    {
        $params = $request->validate([
            'machine_id' => 'required|integer|exists:v2_server_machine,id',
            'limit' => 'nullable|integer|min:10|max:1440',
            'range_hours' => 'nullable|integer|min:1|max:24',
        ]);

        $query = ServerMachineLoadHistory::query()
            ->where('machine_id', $params['machine_id']);

        if (!empty($params['range_hours'])) {
            $query->where('recorded_at', '>=', now()->subHours((int) $params['range_hours'])->timestamp);
        }

        $limit = (int) ($params['limit'] ?? 60);

        $history = $query
            ->orderByDesc('recorded_at')
            ->limit($limit)
            ->get([
                'cpu',
                'mem_total',
                'mem_used',
                'disk_total',
                'disk_used',
                'net_in_speed',
                'net_out_speed',
                'recorded_at',
            ])
            ->reverse()
            ->values();

        return $this->success($history);
    }

    private function buildInstallCommand(Request $request, ServerMachine $machine): string
    {
        $panelUrl = rtrim((string) (admin_setting('app_url') ?: $request->getSchemeAndHttpHost()), '/');
        return MachineInstallCommand::build($panelUrl, $machine->token, $machine->id);
    }

    private function auditTokenAccess(Request $request, ServerMachine $machine, string $action): void
    {
        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return;
            }
            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => $request->getPathInfo(),
                'request_data' => json_encode(['id' => $machine->id], JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Machine token audit log write failed', ['exception' => $e::class]);
        }
    }
}
