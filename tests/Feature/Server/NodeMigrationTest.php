<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\NodeMigration;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class NodeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private string $path;
    private int $a;
    private int $b;
    private int $node;
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = '/api/v2/' . hash('crc32b', config('app.key')) . '/server/manage/';
        $this->admin();
        $this->a = $this->machine('a');
        $this->b = $this->machine('b');
        $this->node = $this->node($this->a);
        Redis::shouldReceive('pipeline')->andReturnUsing(fn () => array_fill(0, Server::count(), 0));
        Redis::shouldReceive('publish')->with('node:push', Mockery::type('string'))
            ->andReturnUsing(function ($channel, $data) {
                $this->events[] = json_decode($data, true);
                return 1;
            });
    }

    private function admin(): void
    {
        Sanctum::actingAs(User::create([
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'password' => 'unused',
            'email' => Str::random(12) . '@example.test', 'is_admin' => true,
        ]));
    }

    private function machine(string $owner): int
    {
        $machine = ServerMachine::create(['name' => $owner, 'token' => Str::random(32), 'is_active' => true]);
        Cache::put("machine_ws_owner:{$machine->id}", $owner, 60);
        return $machine->id;
    }

    private function node(?int $machine, bool $enabled = true): int
    {
        $node = Server::withoutEvents(fn () => Server::create([
            'name' => 'traffic', 'type' => 'vless', 'host' => 'example.test',
            'machine_id' => $machine, 'port' => 443, 'server_port' => 443, 'rate' => 1, 'enabled' => $enabled,
        ])->id);
        if ($machine) {
            Cache::put("node_ws_alive:{$node}", Cache::get("machine_ws_owner:{$machine}"), 60);
        }
        return $node;
    }

    private function requestBody(): array
    {
        return ['original_bindings' => [$this->node => $this->a], 'machine_id' => $this->b];
    }

    private function start(array $payload): string
    {
        return $this->postJson($this->path . 'prepareMigration', $payload)->assertOk()
            ->assertJsonPath('data.state', 'waiting')->json('data.request_id');
    }

    private function state(string $id, string $state): array
    {
        return $this->getJson($this->path . 'migrationStatus?request_id=' . $id)
            ->assertOk()->assertJsonPath('data.state', $state)->json('data.unconfirmed');
    }

    private function ack(string $id, string $status = 'received'): void
    {
        NodeMigration::acknowledge($this->a, 'a', $this->node, ['request_id' => $id, 'status' => $status]);
    }

    public function test_only_current_machine_can_confirm_and_only_an_admin_save_changes_the_binding(): void
    {
        $body = $this->requestBody();
        $id = $this->start($body);
        $this->assertSame([['machine_id' => $this->a, 'event' => 'traffic.flush',
            'data' => ['request_id' => $id, 'node_ids' => [$this->node]]]], $this->events);
        $commit = ['id' => $this->node, 'migration_id' => $id] + $body;
        $this->postJson($this->path . 'update', $commit)->assertStatus(409);

        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $conn = Mockery::mock(TcpConnection::class);
        $conn->machineId = $this->a;
        $conn->wsOwner = 'a';
        NodeRegistry::addMachine($this->a, $conn);
        NodeRegistry::add($this->node, $conn);
        $reply = json_encode(['event' => 'traffic.flushed', 'data' => [
            'request_id' => $id, 'node_id' => $this->node, 'status' => 'received',
        ]]);
        try {
            Cache::put("node_ws_alive:{$this->node}", 'other');
            $worker->onMessage($conn, $reply);
            $this->assertSame([$this->node], $this->state($id, 'waiting'));
            Cache::put("node_ws_alive:{$this->node}", 'a');
            $worker->onMessage($conn, $reply);
            $this->assertSame([], $this->state($id, 'confirmed'));
            $this->assertEquals($this->a, Server::find($this->node)->machine_id);
            $this->postJson($this->path . 'update', $commit)->assertOk();
            $this->assertEquals($this->b, Server::find($this->node)->machine_id);
            $this->postJson($this->path . 'update', $commit)->assertStatus(409);
        } finally {
            NodeRegistry::remove($this->node, $conn);
            NodeRegistry::removeMachine($this->a, $conn);
        }
    }

    public function test_mixed_batch_groups_by_source_and_does_not_commit_partial_results(): void
    {
        $second = $this->node($this->a);
        $third = $this->node($this->b);
        $unchanged = $this->node(null);
        $sources = [$this->node => $this->a, $second => $this->a, $third => $this->b, $unchanged => null];
        $payload = ['machine_id' => null, 'original_bindings' => $sources];
        $id = $this->start($payload);
        $this->assertCount(2, $this->events);
        $this->assertEqualsCanonicalizing([$this->node, $second], $this->events[0]['data']['node_ids']);
        $this->ack($id);
        NodeMigration::acknowledge($this->a, 'a', $second, ['request_id' => $id, 'status' => 'empty']);
        $this->assertSame([$third], $this->state($id, 'waiting'));
        NodeMigration::acknowledge($this->b, 'b', $third, ['request_id' => $id, 'status' => 'failed']);
        $this->assertSame([$third], $this->state($id, 'unconfirmed'));
        $send = ['ids' => array_keys($sources)] + $payload;
        $this->postJson($this->path . 'batchUpdate', $send + ['migration_id' => $id])->assertStatus(409);
        $this->assertSame(3, Server::whereNotNull('machine_id')->count());
        $this->postJson($this->path . 'batchUpdate', $send + ['migration_id' => 'unconfirmed'])->assertOk();
        $this->assertSame(0, Server::whereNotNull('machine_id')->count());
    }

    public function test_stale_attempts_late_receipts_and_different_administrators_cannot_confirm(): void
    {
        $body = $this->requestBody();
        $old = $this->start($body);
        $key = "node_migration:{$old}";
        $op = Cache::get($key);
        $op['deadline'] = microtime(true) - 1;
        Cache::put($key, $op, 10);
        $this->ack($old);
        $this->state($old, 'unconfirmed');
        $new = $this->start($body);
        $this->ack($old);
        $this->ack($new, 'unexpected');
        NodeMigration::acknowledge($this->b, 'b', $this->node, ['request_id' => $new, 'status' => 'received']);
        Cache::put("machine_ws_owner:{$this->a}", 'replacement');
        $this->ack($new);
        $this->state($new, 'waiting');
        Cache::put("machine_ws_owner:{$this->a}", 'a');
        $this->ack($new, 'empty');
        $this->state($new, 'confirmed');
        $send = $body + ['id' => $this->node, 'migration_id' => $new];
        $this->postJson($this->path . 'update', ['machine_id' => null] + $send)->assertStatus(409);
        $this->admin();
        $this->getJson($this->path . 'migrationStatus?request_id=' . $new)->assertStatus(409);
        $this->postJson($this->path . 'update', $send)->assertStatus(409);
        $this->assertEquals($this->a, Server::find($this->node)->machine_id);
    }

    public function test_concurrent_change_rejects_the_whole_batch_even_on_manual_continue(): void
    {
        $second = $this->node(null);
        $body = $this->requestBody();
        $body['original_bindings'][$second] = null;
        $id = $this->start($body);
        $this->ack($id);
        $this->state($id, 'confirmed');
        Server::whereKey($second)->update(['machine_id' => $this->a]);
        $this->postJson($this->path . 'prepareMigration', $body)->assertStatus(409);
        foreach ([$id, 'unconfirmed'] as $decision) {
            $this->postJson($this->path . 'batchUpdate', $body + [
                'ids' => [$second, $this->node], 'migration_id' => $decision,
            ])->assertStatus(409);
        }
        $this->assertSame(2, Server::where('machine_id', $this->a)->count());
    }

    public function test_offline_source_does_not_change_ownership_and_legacy_requests_still_work(): void
    {
        Cache::forget("node_ws_alive:{$this->node}");
        $this->postJson($this->path . 'prepareMigration', $this->requestBody())->assertOk()
            ->assertJsonPath('data.state', 'unconfirmed')->assertJsonPath('data.unconfirmed', [$this->node]);
        Cache::forget("machine_ws_owner:{$this->a}");
        $this->postJson($this->path . 'prepareMigration', $this->requestBody())->assertOk()
            ->assertJsonPath('data.state', 'unconfirmed')->assertJsonPath('data.unconfirmed', [$this->node]);
        $this->assertEmpty($this->events);
        $this->assertEquals($this->a, Server::find($this->node)->machine_id);
        $this->postJson($this->path . 'update', ['id' => $this->node, 'machine_id' => null])->assertOk();
        $this->assertNull(Server::find($this->node)->machine_id);
    }

    public function test_successful_save_consumes_the_receipt_and_reconnect_requires_new_preflight(): void
    {
        $body = $this->requestBody();
        $id = $this->start($body);
        $this->ack($id);
        Cache::put("machine_ws_owner:{$this->a}", 'new');
        Cache::put("node_ws_alive:{$this->node}", 'new');
        $this->postJson($this->path . 'update', $body + [
            'id' => $this->node, 'migration_id' => $id,
        ])->assertStatus(409);

        $new = $this->start($body);
        NodeMigration::acknowledge($this->a, 'new', $this->node, ['request_id' => $new, 'status' => 'empty']);
        $commit = $body + ['ids' => [$this->node], 'migration_id' => $new];
        $this->postJson($this->path . 'batchUpdate', $commit)->assertOk();
        Server::whereKey($this->node)->update(['machine_id' => $this->a]);
        $this->postJson($this->path . 'batchUpdate', $commit)->assertStatus(409);
        $this->assertEquals($this->a, Server::find($this->node)->machine_id);
    }

    public function test_absent_node_invalid_snapshot_and_unconfirmed_save_are_distinct(): void
    {
        $path = $this->path . 'batchUpdate';
        $payload = $this->requestBody() + ['ids' => [$this->node]];
        $this->postJson($path, $payload + ['migration_id' => 'bad'])->assertStatus(422);
        $this->postJson($path, $payload)->assertStatus(409);
        $manual = $payload + ['migration_id' => 'unconfirmed'];
        $this->postJson($path, ['ids' => [$this->node, 99999]] + $manual)->assertStatus(409);
        $this->assertEquals($this->a, Server::find($this->node)->machine_id);
        $this->postJson($path, $manual)->assertOk();
        $this->assertEquals($this->b, Server::find($this->node)->machine_id);
    }

    public function test_unchanged_and_first_bind_need_no_receipt_and_disabled_nodes_cannot_report(): void
    {
        $free = $this->node(null);
        $same = $this->node($this->b);
        $payload = ['machine_id' => $this->b, 'original_bindings' => [$free => null, $same => $this->b]];
        $this->postJson($this->path . 'batchUpdate', $payload + ['ids' => [$free, $same]])->assertOk();
        $this->assertEquals($this->b, Server::find($free)->machine_id);
        $off = $this->node($this->a, false);
        $this->postJson($this->path . 'prepareMigration', [
            'machine_id' => null, 'original_bindings' => [$off => $this->a],
        ])->assertOk()->assertJsonPath('data.state', 'unconfirmed')->assertJsonPath('data.unconfirmed', [$off]);
        $this->assertEquals($this->a, Server::find($off)->machine_id);
    }

    private function revision(): string
    {
        $node = collect($this->getJson($this->path . 'getNodes')->assertOk()->json('data'))
            ->firstWhere('id', $this->node);
        $this->assertNotEmpty($node['edit_revision']);
        return $node['edit_revision'];
    }

    private function form(): array
    {
        return [
            'id' => $this->node, 'name' => 'changed', 'type' => 'vless', 'host' => 'example.test',
            'port' => '443', 'server_port' => 443, 'rate' => 1, 'enabled' => true,
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp'],
        ] + $this->requestBody();
    }

    public function test_disabled_destination_rejects_preflight_and_all_writes_including_manual_continue(): void
    {
        ServerMachine::whereKey($this->b)->update(['is_active' => false]);
        $body = $this->requestBody();
        $this->postJson($this->path . 'prepareMigration', $body)
            ->assertStatus(409)->assertJsonPath('message', '目标机器已停用，请选择其他机器');
        $this->assertEmpty($this->events);
        $manual = ['id' => $this->node, 'migration_id' => 'unconfirmed'] + $body;
        $this->postJson($this->path . 'update', $manual)->assertStatus(409);
        $this->postJson($this->path . 'save', $manual + $this->form() + ['original_revision' => $this->revision()])
            ->assertStatus(409)->assertJsonPath('message', '目标机器已停用，请选择其他机器');
        $this->postJson($this->path . 'update', ['id' => $this->node, 'machine_id' => $this->b])->assertStatus(409);
        $this->assertEquals($this->a, Server::find($this->node)->machine_id);
    }

    public function test_target_disabled_after_receipts_rejects_whole_batch_until_reenabled(): void
    {
        $second = $this->node($this->a);
        $body = $this->requestBody();
        $body['original_bindings'][$second] = $this->a;
        $id = $this->start($body);
        $this->ack($id);
        NodeMigration::acknowledge($this->a, 'a', $second, ['request_id' => $id, 'status' => 'empty']);
        $this->state($id, 'confirmed');
        ServerMachine::whereKey($this->b)->update(['is_active' => false]);
        $send = $body + ['ids' => [$this->node, $second]];
        foreach ([$id, 'unconfirmed'] as $receipt) {
            $this->postJson($this->path . 'batchUpdate', $send + ['migration_id' => $receipt])->assertStatus(409);
            $this->assertSame(2, Server::where('machine_id', $this->a)->count());
        }
        ServerMachine::whereKey($this->b)->update(['is_active' => true]);
        Cache::forget("machine_ws_owner:{$this->b}");
        $retry = $this->start($body);
        $this->ack($retry);
        NodeMigration::acknowledge($this->a, 'a', $second, ['request_id' => $retry, 'status' => 'received']);
        $this->postJson($this->path . 'batchUpdate', $send + ['migration_id' => $retry])->assertOk();
        $this->assertSame(2, Server::where('machine_id', $this->b)->count());
    }

    public function test_disabled_source_does_not_block_local_edits_exit_unbind_or_inactive_staging(): void
    {
        ServerMachine::whereKey($this->a)->update(['is_active' => false]);
        $this->postJson($this->path . 'save', [
            'machine_id' => $this->a, 'original_revision' => $this->revision(),
        ] + $this->form())->assertOk();
        $this->assertSame('changed', Server::find($this->node)->name);
        $free = $this->node(null);
        $this->postJson($this->path . 'update', ['id' => $free, 'machine_id' => $this->a])->assertStatus(409);
        $off = $this->node(null, false);
        $this->postJson($this->path . 'update', ['id' => $off, 'machine_id' => $this->a])->assertOk();
        $this->postJson($this->path . 'update', [
            'id' => $off, 'machine_id' => null, 'original_bindings' => [$off => $this->a],
            'migration_id' => 'unconfirmed',
        ])->assertOk();
        Cache::forget("machine_ws_owner:{$this->a}");
        $this->postJson($this->path . 'prepareMigration', $this->requestBody())
            ->assertOk()->assertJsonPath('data.state', 'unconfirmed');
        $this->postJson($this->path . 'update', $this->requestBody() + [
            'id' => $this->node, 'migration_id' => 'unconfirmed',
        ])->assertOk();
        $this->assertEquals($this->b, Server::find($this->node)->machine_id);
    }

    public function test_binding_only_keeps_concurrent_settings_and_rejects_changed_enabled_state(): void
    {
        $body = $this->requestBody() + ['original_enabled' => [$this->node => true]];
        $id = $this->start($body);
        $this->ack($id);
        Server::whereKey($this->node)->update(['enabled' => false]);
        $this->postJson($this->path . 'prepareMigration', $body)->assertStatus(409);
        foreach ([$id, 'unconfirmed'] as $receipt) {
            $this->postJson($this->path . 'update', $body + ['id' => $this->node, 'migration_id' => $receipt])
                ->assertStatus(409);
        }
        $this->assertFalse(Server::find($this->node)->enabled);
        Server::whereKey($this->node)->update(['enabled' => true, 'port' => '8443']);
        $fresh = $this->start($body);
        $this->ack($fresh);
        Server::whereKey($this->node)->update(['server_port' => 8443]);
        $this->postJson($this->path . 'update', $body + ['id' => $this->node, 'migration_id' => $fresh])->assertOk();
        $node = Server::find($this->node);
        $this->assertEquals([$this->b, 8443, 8443], [$node->machine_id, $node->port, $node->server_port]);
    }

    public function test_full_edit_checks_revision_before_dispatch_and_after_ack_even_in_the_same_second(): void
    {
        $this->freezeTime();
        $body = $this->requestBody() + ['original_revision' => $this->revision()];
        $id = $this->start($body);
        $this->ack($id);
        Server::whereKey($this->node)->update(['port' => '8443']);
        $this->postJson($this->path . 'prepareMigration', $body)->assertStatus(409);
        $this->assertCount(1, $this->events);
        foreach ([$id, 'unconfirmed'] as $receipt) {
            $this->postJson($this->path . 'save', $body + $this->form() + ['migration_id' => $receipt])->assertStatus(409);
        }
        $this->postJson($this->path . 'save', $this->form() + ['migration_id' => 'unconfirmed'])->assertStatus(409);
        $node = Server::find($this->node);
        $this->assertEquals([$this->a, 8443, 'traffic'], [$node->machine_id, $node->port, $node->name]);
    }

    public function test_live_counters_and_sorting_do_not_invalidate_a_config_edit(): void
    {
        $body = $this->requestBody() + ['original_revision' => $this->revision()];
        $id = $this->start($body);
        $this->ack($id);
        $this->travel(2)->seconds();
        Server::whereKey($this->node)->update(['u' => 73, 'd' => 200, 'sort' => 4]);
        $this->assertSame($body['original_revision'], $this->revision());
        $this->postJson($this->path . 'save', $body + $this->form() + ['migration_id' => $id])->assertOk();
        $node = Server::find($this->node);
        $this->assertEquals([$this->b, 73, 200, 4, 'changed'], [$node->machine_id, $node->u, $node->d, $node->sort, $node->name]);
    }
}
