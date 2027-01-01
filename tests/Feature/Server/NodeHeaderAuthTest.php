<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Support\NodeCredential;
use App\Support\PanelDnsRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class NodeHeaderAuthTest extends TestCase
{
    use RefreshDatabase;

    private function header(string $token): string
    {
        return 'Bearer xbnode1.' . rtrim(strtr(base64_encode($token), '+/', '-_'), '=');
    }

    public function test_strict_decoding_requires_a_single_source_and_does_not_change_the_request(): void
    {
        $token = '节点+/&%?= A';
        $value = $this->header($token);
        $this->assertSame($token, NodeCredential::resolve([], ['token' => $token]));
        $this->assertSame($token, NodeCredential::resolve([$value], []));
        foreach ([[$value, $value], [''], ['Bearer other'], ['Bearer xbnode1.'], ['Bearer xbnode1.YR'],
            ['Bearer xbnode1._w'], [$value . '='], [$value . ', ' . $value], ['Bearer xbnode2.YQ']] as $bad) {
            $this->assertNull(NodeCredential::resolve($bad, []));
        }
        foreach (['', $token, null, []] as $other) {
            $this->assertNull(NodeCredential::resolve([$value], ['token' => $other]));
        }

        $request = Request::create('/api/v2/server/config?node_id=23');
        $request->headers->set('Authorization', $value);
        $this->assertSame($token, NodeCredential::validationInput($request)['token']);
        $this->assertFalse($request->has('token'));
        $this->assertSame('node_id=23', $request->getQueryString());
    }

    public function test_handshake_advertisement_is_independent_of_ws_and_get_acceptance(): void
    {
        $token = 'control+轮换?=/%&';
        admin_setting(['server_token' => $token, 'server_ws_enable' => 0]);
        $headers = ['Authorization' => $this->header($token)];
        foreach ([false, true] as $advertise) {
            config(['node_auth.header_auth_v1' => $advertise]);
            $this->postJson('/api/v2/server/handshake', ['token' => $token])
                ->assertOk()->assertJsonPath('capabilities.node_header_auth_v1', $advertise)
                ->assertJsonPath('websocket.enabled', false)->assertJsonStructure(['capabilities' => ['traffic_batch_v1']]);
            $this->getJson('/api/v1/server/UniProxy/user?node_id=absent', $headers)
                ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');
        }

        $this->postJson('/api/v2/server/handshake', [], $headers)->assertUnprocessable();
        $this->getJson('/api/v1/server/TrojanTidalab/user?node_id=1', $headers)->assertUnprocessable();
        $this->getJson('/api/v1/server/UniProxy/alivelist?node_id=1', $headers)->assertUnprocessable();
    }

    public function test_header_auth_preserves_config_rejection_and_resolver_negotiation(): void
    {
        $static = 'resolver + static';
        admin_setting(['server_token' => $static, 'server_ws_enable' => 0]);
        $machine = ServerMachine::create(['name' => 'zone', 'token' => 'resolver + machine', 'is_active' => true]);
        $rule = ServerRoute::create([
            'remarks' => 'resolver', 'action' => 'resolve', 'match' => ['example.test'], 'action_value' => '127.0.0.1:53',
        ]);
        $node = Server::create([
            'name' => 'resolver', 'type' => 'vless', 'host' => 'example.test', 'port' => 443,
            'server_port' => 443, 'rate' => 1, 'enabled' => true, 'machine_id' => $machine->id,
            'protocol_settings' => ['network' => 'tcp'],
        ]);
        PanelDnsRoute::observe($node, true);
        $node->update(['route_ids' => [$rule->id]]);
        foreach ([
            "/api/v1/server/UniProxy/config?node_id=$node->id" => $static,
            "/api/v2/server/config?node_id=$node->id&machine_id=$machine->id" => $machine->token,
        ] as $url => $token) {
            $headers = ['Authorization' => $this->header($token)];
            $this->getJson($url, $headers)->assertConflict()->assertHeader('X-Xboard-Config-Error', 'dns_resolve_unsupported');
            $this->getJson($url, $headers + ['X-Xboard-DNS-Resolve' => '1'])->assertOk();
        }
    }

    public function test_node_config_and_user_get_use_existing_static_and_machine_authorization(): void
    {
        $static = '009/+= 静态';
        $machine = ServerMachine::create(['name' => 'zone', 'token' => '机器+/%&?', 'is_active' => true]);
        admin_setting(['server_token' => $static]);
        $node = Server::withoutEvents(fn () => Server::forceCreate([
            'name' => 'node', 'type' => 'vless', 'host' => 'example.test', 'port' => 443,
            'server_port' => 443, 'rate' => 1, 'enabled' => true, 'machine_id' => $machine->id,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 0],
        ]));
        foreach (['config', 'user'] as $action) {
            $base = "/api/v2/server/$action?node_id=$node->id";
            $v1 = "/api/v1/server/UniProxy/$action?node_id=$node->id&node_type=vless";
            $bound = "$base&machine_id=$machine->id";
            foreach ([$v1 => $static, $base => $static, $bound => $machine->token] as $url => $secret) {
                $headers = ['Authorization' => $this->header($secret)];
                $legacy = $this->getJson($url . '&token=' . rawurlencode($secret))->assertOk();
                $current = $this->getJson($url, $headers)->assertOk();
                $this->assertSame($legacy->json(), $current->json());
                $this->getJson($url, $headers + ['If-None-Match' => $current->headers->get('ETag')])
                    ->assertNotModified();
                $this->getJson($url . '&token=' . rawurlencode($secret), $headers)->assertUnprocessable();
                $this->getJson($url . '&token=', $headers)->assertUnprocessable();
                $this->getJson($url, ['Authorization' => 'Bearer other'])->assertUnprocessable();
                $this->getJson($url)->assertUnprocessable();
            }
            $this->getJson($bound, ['Authorization' => $this->header($static)])->assertUnauthorized();
            $this->getJson($v1, ['Authorization' => $this->header($machine->token)])
                ->assertUnprocessable()->assertHeaderMissing('X-Xboard-Node-State');
        }
        $headers = ['Authorization' => $this->header($machine->token)];
        $node->forceFill(['enabled' => false])->saveQuietly();
        $this->getJson($bound, $headers)->assertStatus(400);
        $node->forceFill(['enabled' => true, 'machine_id' => null])->saveQuietly();
        $this->getJson($bound, $headers)->assertStatus(400);
        $machine->forceFill(['is_active' => false])->saveQuietly();
        $this->getJson($bound, $headers)->assertForbidden();
    }
}
