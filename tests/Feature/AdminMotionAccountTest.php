<?php

namespace Tests\Feature;

use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminMotionAccountTest extends TestCase
{
    use RefreshDatabase;

    private function account(bool $admin, bool $staff = false, bool $blocked = false): User
    {
        $user = User::create([
            'email' => uniqid() . '@example.test', 'password' => 'test', 'uuid' => Helper::guid(true),
            'token' => Helper::guid(), 'is_admin' => $admin, 'is_staff' => $staff, 'banned' => $blocked,
        ]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    public function test_preference_id_only_appears_in_the_signed_in_v2_administrators_own_profile(): void
    {
        $this->getJson('/api/v2/user/info')->assertForbidden()->assertJsonMissingPath('data.admin_preference_id');
        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$admin, $staff]) {
            $user = $this->account($admin, $staff);
            $legacy = $this->getJson('/api/v1/user/info')->assertOk()
                ->assertJsonMissingPath('data.admin_preference_id')->json('data');
            $data = $this->getJson('/api/v2/user/info?id=999')->assertOk()
                ->assertJsonPath('data.email', $user->email)->json('data');
            if ($admin) {
                $this->assertSame((string) $user->getKey(), $data['admin_preference_id']);
                unset($data['admin_preference_id']);
            }
            $this->assertSame($legacy, $data);
        }
        $this->account(true, false, true);
        $this->getJson('/api/v2/user/info')->assertForbidden()->assertJsonMissingPath('data.admin_preference_id');
    }

    public function test_security_reset_preserves_the_preference_key(): void
    {
        $user = $this->account(true);
        $id = (string) $user->getKey();
        $uuid = $user->uuid;
        $this->getJson('/api/v2/user/resetSecurity')->assertOk();
        $this->assertNotSame($uuid, $user->refresh()->uuid);
        $this->actingAs($user, 'sanctum')->getJson('/api/v2/user/info')
            ->assertOk()->assertJsonPath('data.admin_preference_id', $id);
    }
}
