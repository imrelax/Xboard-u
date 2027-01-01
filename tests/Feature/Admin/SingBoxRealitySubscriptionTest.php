<?php

namespace Tests\Feature\Admin;

use App\Models\SubscribeTemplate;
use App\Protocols\SingBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SingBoxRealitySubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private function node(string $type, string $tag, int|string $mode, array $extra = []): array
    {
        return [
            'type' => $type, 'name' => $tag, 'host' => 'node.example.test', 'port' => 443,
            'protocol_settings' => $extra + [
                'network' => 'tcp', 'tls' => $mode, 'tls_settings' => ['server_name' => 'tls.example.test'],
                'reality_settings' => [
                    'server_name' => 'target.example.test', 'public_key' => 'fixture-public',
                    'private_key' => 'fixture-private', 'short_id' => '1122',
                ],
            ],
        ];
    }

    private function outbounds(array $nodes): array
    {
        $protocol = new SingBox(['uuid' => 'fixture-user'], $nodes, 'sing-box', '1.14.11');
        $response = $protocol->handle();
        $this->assertStringNotContainsString('fixture-private', $response->getContent());
        return array_column($response->getData(true)['outbounds'], null, 'tag');
    }

    public function test_mixed_reality_subscription_supplies_only_usable_fingerprints(): void
    {
        $nodes = $expected = [];
        foreach (['vless', 'trojan'] as $type) {
            foreach ([
                [], ['utls' => null], ['utls' => ['fingerprint' => 'ios']],
                ['utls' => ['enabled' => false, 'fingerprint' => 'edge']],
            ] as $extra) {
                $tag = 'default-' . count($nodes);
                $nodes[] = $this->node($type, $tag, 2, $extra);
                $expected[$tag] = ['chrome'];
            }
            foreach (['chrome', 'firefox', 'safari', 'ios', 'android', 'edge', '360', 'qq', 'randomized',
                'chrome_pq', 'random', 'obsolete', '', null, [], 360] as $fp) {
                $tag = 'explicit-' . count($nodes);
                $nodes[] = $this->node($type, $tag, '2', ['utls' => ['enabled' => true, 'fingerprint' => $fp]]);
                $expected[$tag] = match ($fp) {
                    'random' => ['chrome', 'firefox', 'safari', 'ios', 'edge', 'qq'],
                    'obsolete', '', null, [], 360 => ['chrome'],
                    default => [$fp],
                };
            }
        }
        $out = $this->outbounds($nodes);
        foreach ($expected as $tag => $allowed) {
            $tls = $out[$tag]['tls'];
            $this->assertTrue($tls['utls']['enabled']);
            $this->assertContains($tls['utls']['fingerprint'], $allowed);
            $this->assertFalse($tls['insecure']);
            $this->assertSame('target.example.test', $tls['server_name']);
            $this->assertSame(['enabled' => true, 'public_key' => 'fixture-public', 'short_id' => '1122'], $tls['reality']);
        }
    }

    public function test_plain_tls_and_template_outbounds_are_unchanged(): void
    {
        $manual = ['type' => 'vless', 'tag' => 'custom', 'tls' => ['enabled' => true, 'reality' => ['enabled' => true]]];
        SubscribeTemplate::setContent('singbox', json_encode(['outbounds' => [
            $manual, ['type' => 'selector', 'tag' => 'group', 'outbounds' => ['custom']],
        ]]));
        try {
            $nodes = [
                $this->node('vless', 'plain', 0),
                $this->node('trojan', 'filtered', 2, ['network' => 'xhttp']),
                $this->node('vless', 'vision', 2, ['flow' => 'xtls-rprx-vision']),
            ];
            foreach (['vless', 'trojan', 'vmess'] as $type) {
                $nodes[] = $this->node($type, $type, '1');
                $nodes[] = $this->node($type, "$type-utls", 1, ['utls' => ['enabled' => true, 'fingerprint' => 'ios']]);
            }
            $out = $this->outbounds($nodes);
            $this->assertSame($manual, $out['custom']);
            $this->assertArrayNotHasKey('tls', $out['plain']);
            $this->assertArrayNotHasKey('filtered', $out);
            $this->assertSame('xtls-rprx-vision', $out['vision']['flow']);
            $this->assertSame('chrome', $out['vision']['tls']['utls']['fingerprint']);
            foreach (['vless', 'trojan', 'vmess'] as $type) {
                $this->assertArrayNotHasKey('utls', $out[$type]['tls']);
                $this->assertArrayNotHasKey('reality', $out[$type]['tls']);
                $this->assertSame('ios', $out["$type-utls"]['tls']['utls']['fingerprint']);
            }
            $this->assertSame(array_values(array_diff(array_keys($out), ['group'])), $out['group']['outbounds']);
        } finally {
            SubscribeTemplate::flushCache('singbox');
        }
    }
}
