<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Support\ServerTransport;
use App\WebSocket\NodeEventHandlers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class CertificateConfigTest extends TestCase
{
    use RefreshDatabase;

    private const PEM = [
        'cert_content' => "-----BEGIN CERTIFICATE-----\nTEST\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nCHAIN\n-----END CERTIFICATE-----",
        'key_content' => "-----BEGIN EC PRIVATE KEY-----\r\nTEST\r\n-----END EC PRIVATE KEY-----",
    ];
    private const FILES = [
        'cert_file' => '/etc/certs/fullchain.pem',
        'key_file' => '/etc/certs/privkey.pem',
    ];

    private function adminPath(): string
    {
        return '/api/v2/' . hash('crc32b', config('app.key')) . '/server/manage';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'uuid' => '7f894d8b-0d1c-4612-a901-b1475c06f513', 'token' => str_repeat('a', 32),
            'email' => 'admin@example.test', 'password' => bcrypt('test-password'), 'is_admin' => true,
        ]));
        admin_setting(['server_ws_enable' => 0]);
    }

    private function node(array $extra = []): Server
    {
        return Server::create(array_merge([
            'name' => 'local-hy2', 'type' => 'hysteria', 'host' => '127.0.0.1',
            'port' => 18443, 'server_port' => 18443, 'rate' => 1, 'group_ids' => [],
            'protocol_settings' => ['version' => 2, 'tls' => ['server_name' => 'localhost'], 'bandwidth' => ['up' => 100, 'down' => 100], 'obfs' => ['open' => false, 'type' => 'salamander', 'password' => '']],
        ], $extra));
    }

    public function test_empty_legacy_certificate_values_are_objects_without_database_writes(): void
    {
        foreach (['[]', '{}', null] as $raw) {
            $node = $this->node();
            DB::table('v2_server')->where('id', $node->id)->update(['cert_config' => $raw]);
        }
        $before = DB::table('v2_server')->orderBy('id')->get()->toJson();
        $result = $this->getJson($this->adminPath() . '/getNodes')->assertOk();
        $data = json_decode($result->getContent())->data;
        $this->assertCount(3, $data);
        foreach ($data as $item) {
            $this->assertInstanceOf(\stdClass::class, $item->cert_config);
            $this->assertSame([], get_object_vars($item->cert_config));
        }
        $this->assertSame($before, DB::table('v2_server')->orderBy('id')->get()->toJson());
    }

    public function test_certificate_save_reopen_and_node_delivery_preserve_all_content(): void
    {
        $node = $this->node(['cert_config' => []]);
        $payload = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data.0');
        $payload['cert_config'] = [
            'cert_mode' => 'content', 'cert_domain' => 'localhost',
            'cert_content' => "LOCAL_TEST_CERTIFICATE\nsecond line",
            'key_content' => "LOCAL_TEST_PRIVATE_KEY\nsecond line",
            'future_extension' => ['preserve' => true],
        ];
        $this->postJson($this->adminPath() . '/save', $payload)->assertOk()->assertJson(['data' => true]);
        $this->assertJsonStringEqualsJsonString(json_encode($payload['cert_config']), json_encode($node->fresh()->cert_config));
        $reopened = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data.0.cert_config');
        $this->assertJsonStringEqualsJsonString(json_encode($payload['cert_config']), json_encode($reopened));
        $this->assertJsonStringEqualsJsonString(json_encode($payload['cert_config']), json_encode(ServerService::buildNodeConfig($node->fresh())['cert_config']));
    }

    public function test_existing_certificate_modes_and_unknown_fields_remain_unchanged(): void
    {
        foreach (['content', 'dns', 'http', 'self', 'none'] as $mode) {
            $cert = ['cert_mode' => $mode, 'custom_option' => 'retain-me'];
            $node = $this->node(['cert_config' => $cert]);
            $data = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data');
            $item = collect($data)->firstWhere('id', $node->id);
            $this->assertSame($cert, $item['cert_config']);
            $this->assertSame($cert, $node->fresh()->cert_config);
        }
    }

    public function test_legacy_manual_input_is_fixed_for_the_editor_and_node_without_a_database_write(): void
    {
        $machine = ServerMachine::create(['name' => 'local', 'token' => 'test-machine', 'is_active' => true]);
        $node = $this->node(['machine_id' => $machine->id, 'enabled' => true, 'port' => 60000, 'server_port' => 60000]);
        $url = "/api/v2/server/config?machine_id={$machine->id}&node_id={$node->id}&token=test-machine";
        $paths = ['cert_content' => self::FILES['cert_file'], 'key_content' => self::FILES['key_file']];
        foreach ([
            [['cert_mode' => 'file'] + self::PEM, ['cert_mode' => 'content'] + self::PEM],
            [['mode' => 'file', 'cert_file' => '', 'key_file' => null] + self::PEM, ['cert_mode' => 'content'] + self::PEM],
            [['cert_mode' => 'file'] + $paths, ['cert_mode' => 'file'] + self::FILES],
        ] as [$legacy, $expected]) {
            $extra = ['domain' => 'localhost', 'extension' => ['retain' => true]];
            $node->update(['cert_config' => $legacy + $extra]);
            $payload = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data.0');
            $this->assertEquals($expected + $extra, $payload['cert_config']);
            $this->assertEquals($expected + $extra, $this->getJson($url)->assertOk()->json('cert_config'));
            $this->assertEquals($legacy + $extra, $node->fresh()->cert_config);

            // Cached copies of the previous admin UI still submit the old shape.
            $payload['cert_config'] = $legacy + $extra;
            $this->postJson($this->adminPath() . '/save', $payload)->assertOk();
            $this->assertEquals($expected + $extra, $node->fresh()->cert_config);
        }
    }

    public function test_explicit_mode_wins_and_inactive_manual_fields_are_removed(): void
    {
        $node = $this->node();
        $payload = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data.0');
        foreach (['file' => self::FILES, 'content' => self::PEM, 'self' => [], 'none' => []] as $mode => $fields) {
            $cert = ['cert_mode' => $mode, 'domain' => 'localhost'];
            $payload['cert_config'] = $cert + self::FILES + self::PEM;
            $this->postJson($this->adminPath() . '/save', $payload)->assertOk();
            $this->assertEquals($cert + $fields, $node->fresh()->cert_config);
            $config = ServerService::buildNodeConfig($node->fresh());
            if ($mode === 'none') {
                $this->assertArrayNotHasKey('cert_config', $config);
            } else {
                $this->assertEquals($cert + $fields, $config['cert_config']);
            }
        }
    }

    public function test_legacy_pem_reaches_single_node_and_machine_sync_but_not_subscriptions(): void
    {
        admin_setting(['server_token' => 'cert-node-token']);
        $node = $this->node(['cert_config' => ['cert_mode' => 'file'] + self::PEM]);
        $expected = ['cert_mode' => 'content'] + self::PEM;
        $url = "/api/v1/server/UniProxy/config?node_id={$node->id}&node_type=hysteria&token=cert-node-token";
        $this->assertEquals($expected, $this->getJson($url)->assertOk()->json('cert_config'));

        $frames = [];
        $conn = Mockery::mock(TcpConnection::class);
        $conn->machineNodeIds = [$node->id];
        $conn->shouldReceive('send')->twice()->andReturnUsing(function ($payload) use (&$frames) {
            $frames[] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            return true;
        });
        NodeRegistry::add($node->id, $conn);
        try {
            NodeEventHandlers::pushFullSync($conn, $node);
        } finally {
            NodeRegistry::remove($node->id, $conn);
        }
        $this->assertSame('sync.config', $frames[0]['event']);
        $this->assertSame($node->id, $frames[0]['data']['node_id']);
        $this->assertEquals($expected, $frames[0]['data']['config']['cert_config']);
        $this->assertArrayNotHasKey('cert_config', ServerTransport::clientPayload($node->toArray()));
    }

    public function test_empty_incomplete_or_mixed_manual_pairs_cannot_overwrite_an_existing_certificate(): void
    {
        $original = ['cert_mode' => 'file'] + self::FILES;
        $node = $this->node(['cert_config' => $original]);
        $payload = $this->getJson($this->adminPath() . '/getNodes')->assertOk()->json('data.0');
        foreach ([
            ['cert_mode' => 'file'],
            ['cert_mode' => 'file', 'cert_file' => '/cert.pem', 'key_file' => '   '],
            ['cert_mode' => 'file', 'cert_file' => '/cert.pem', 'key_file' => self::PEM['key_content']],
            ['cert_mode' => 'file', 'cert_content' => '/cert.pem', 'key_content' => self::PEM['key_content']],
            ['cert_mode' => 'content', 'cert_content' => self::PEM['cert_content']],
            ['cert_mode' => 'content', 'key_content' => []] + self::PEM,
        ] as $invalid) {
            $payload['cert_config'] = $invalid;
            $this->postJson($this->adminPath() . '/save', $payload)->assertUnprocessable();
            $this->assertEquals($original, $node->fresh()->cert_config);
        }
    }

    public function test_certificate_fix_covers_all_tls_protocols(): void
    {
        foreach (['hysteria', 'vless', 'trojan', 'tuic', 'anytls', 'vmess', 'shadowsocks'] as $type) {
            $node = $this->node(['cert_config' => []]);
            DB::table('v2_server')->where('id', $node->id)->update(['type' => $type, 'protocol_settings' => '{}']);
        }
        $data = json_decode($this->getJson($this->adminPath() . '/getNodes')->assertOk()->getContent())->data;
        $this->assertCount(7, $data);
        foreach ($data as $node) {
            $this->assertInstanceOf(\stdClass::class, $node->cert_config);
        }
    }

    public function test_anonymous_requests_cannot_read_certificate_material(): void
    {
        $this->app['auth']->forgetGuards();
        $this->node(['cert_config' => ['cert_mode' => 'content', 'key_content' => 'LOCAL_TEST_PRIVATE_KEY']]);
        $this->getJson($this->adminPath() . '/getNodes')->assertStatus(403);
    }
}
