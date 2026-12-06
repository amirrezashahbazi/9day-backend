<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_inline_update_profile_fields(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $user = User::factory()->create([
            'mobile' => '09125550201',
            'first_name' => 'علی',
            'last_name' => 'قدیمی',
            'status' => UserStatus::Active,
            'phone_verified_at' => now(),
            'access_granted_at' => now(),
            'registration_step' => 7,
            'registration_completed_at' => now(),
        ]);
        $user->syncRoles([UserRole::Athlete]);

        $updated = $this->withToken($token)->patchJson("/api/admin/users/{$user->id}/profile", [
            'first_name' => 'امیررضا',
            'last_name' => 'شهبازی',
            'father_name' => 'محمد',
        ])->assertOk()->json('user');

        $this->assertSame('امیررضا', $updated['first_name']);
        $this->assertSame('شهبازی', $updated['last_name']);
        $this->assertSame('محمد', $updated['father_name']);
        $this->assertSame('امیررضا', $user->fresh()->first_name);
    }

    public function test_federation_inquiry_user_can_be_created_without_phone_verification(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $created = $this->withToken($token)->postJson('/api/admin/users', [
            'mobile' => '09125550202',
            'first_name' => 'استعلام',
            'last_name' => 'فدراسیون',
            'grant_access' => true,
            'federation_inquiry' => true,
            'skip_phone_verification' => true,
        ])->assertCreated()->json('user');

        $this->assertSame('active', $created['status']);
        $this->assertNull($created['phone_verified_at'] ?? null);

        $row = User::query()->findOrFail($created['id']);
        $this->assertNull($row->phone_verified_at);
        $this->assertNotNull($row->access_granted_at);
    }

    private function staffToken(): string
    {
        return $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk()->json('token');
    }
}
