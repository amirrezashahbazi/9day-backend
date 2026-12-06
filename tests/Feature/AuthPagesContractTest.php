<?php

namespace Tests\Feature;

use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesUsers;
use Tests\TestCase;

class AuthPagesContractTest extends TestCase
{
    use AuthenticatesUsers, RefreshDatabase;

    public function test_staff_login_and_me_endpoint(): void
    {
        $this->seed(SuperAdminSeeder::class);

        $login = $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk();

        $login->assertJsonStructure(['token', 'user' => ['id', 'mobile', 'role']]);
        $this->assertSame('super_admin', $login->json('user.role'));

        $this->withToken($login->json('token'))->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.mobile', SuperAdminSeeder::MOBILE);
    }

    public function test_otp_request_returns_ok_for_login_purpose(): void
    {
        $this->seed(SuperAdminSeeder::class);

        $response = $this->postJson('/api/auth/otp/request', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'purpose' => 'login',
        ])->assertOk();

        $payload = $response->json();
        $this->assertIsArray($payload);
        $this->assertTrue(isset($payload['message']) || isset($payload['debug_code']) || isset($payload['resend_in']));
    }

    public function test_otp_verify_issues_token_for_existing_staff(): void
    {
        $this->seed(SuperAdminSeeder::class);

        $token = $this->loginUser(SuperAdminSeeder::MOBILE);
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.mobile', SuperAdminSeeder::MOBILE);
    }
}
