<?php

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseField;
use App\Models\CourseLevel;
use App\Models\CourseType;
use App\Models\Lane;
use App\Models\LaneRental;
use App\Models\LaneType;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AccessCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_with_users_update_can_enroll_and_replace_card_for_remaining_sessions(): void
    {
        $this->seed(SuperAdminSeeder::class);
        Http::fake([
            'console.melipayamak.com/*' => Http::response('123456789012345678', 200),
            '*/Api/V1/Command/SetUserInfo' => Http::response(['success' => true, 'message' => 'ok'], 200),
        ]);

        $admin = User::factory()->admin()->create(['mobile' => '09127770001']);
        $admin->syncPermissions(['users.update', 'panel.access', 'users.view']);

        $athlete = User::factory()->create([
            'mobile' => '09127770002',
            'status' => UserStatus::Active,
            'first_name' => 'علی',
            'last_name' => 'صالحی',
            'access_card_number' => '1001001',
            'access_card_enrolled_at' => now(),
            'access_granted_at' => now(),
            'registration_step' => 7,
            'registration_completed_at' => now(),
            'phone_verified_at' => now(),
        ]);
        $athlete->syncRoles([UserRole::Athlete]);

        $course = $this->makeCourse();
        $enrollment = CourseEnrollment::query()->create([
            'user_id' => $athlete->id,
            'course_id' => $course->id,
            'sessions_total' => 12,
            'sessions_remaining' => 7,
            'status' => EnrollmentStatus::Active,
            'access_card_number' => '1001001',
            'activated_at' => now(),
        ]);

        $laneType = LaneType::query()->create(['name' => 'طولی']);
        $lane = Lane::query()->create([
            'title' => 'لاین تست کارت',
            'lane_type_id' => $laneType->id,
            'fee' => 1000000,
            'min_people' => 1,
            'max_people' => 2,
        ]);
        $rental = LaneRental::query()->create([
            'lane_id' => $lane->id,
            'renter_user_id' => $athlete->id,
            'students_count' => 1,
            'sessions_total' => 8,
            'sessions_remaining' => 3,
            'access_card_number' => '1001001',
            'created_by' => $admin->id,
        ]);

        Auth::forgetGuards();
        $token = $this->postJson('/api/auth/staff/login', [
            'mobile' => '09127770001',
            'password' => 'password-test',
        ])->assertOk()->json('token');

        $list = $this->withToken($token)->getJson('/api/admin/users/'.$athlete->id.'/access-cards')
            ->assertOk()
            ->json('data');

        $kinds = collect($list)->pluck('kind')->all();
        $this->assertContains('profile', $kinds);
        $this->assertContains('course_enrollment', $kinds);
        $this->assertContains('lane_rental', $kinds);

        $this->withToken($token)->postJson('/api/admin/users/'.$athlete->id.'/access-card', [
            'card_number' => '2002002',
            'kind' => 'course_enrollment',
            'target_id' => $enrollment->id,
        ])->assertOk()->assertJsonPath('user.access_card_number', '2002002');

        $enrollment->refresh();
        $athlete->refresh();
        $this->assertSame('2002002', $enrollment->access_card_number);
        $this->assertSame('2002002', $athlete->access_card_number);
        $this->assertSame(7, $enrollment->sessions_remaining);

        $this->withToken($token)->postJson('/api/admin/users/'.$athlete->id.'/access-card', [
            'card_number' => '3003003',
            'kind' => 'lane_rental',
            'target_id' => $rental->id,
        ])->assertOk();

        $rental->refresh();
        $this->assertSame('3003003', $rental->access_card_number);

        $this->withToken($token)->deleteJson('/api/admin/users/'.$athlete->id.'/access-card', [
            'kind' => 'lane_rental',
            'target_id' => $rental->id,
        ])->assertOk()->assertJsonPath('cleared_card', '3003003');

        $rental->refresh();
        $this->assertNull($rental->access_card_number);
    }

    public function test_admin_without_permission_cannot_manage_cards(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $admin = User::factory()->admin()->create(['mobile' => '09127770011']);
        $updateId = Permission::query()->where('name', 'users.update')->value('id');
        if ($updateId) {
            $admin->permissions()->detach($updateId);
        }
        // Strip role-level users.update if present via syncing empty direct perms and removing from role is heavy;
        // instead create athlete and call as admin after removing permission from admin role association via syncPermissions only.
        $admin->syncPermissions(['panel.access', 'users.view']);

        $athlete = User::factory()->create([
            'mobile' => '09127770012',
            'status' => UserStatus::Active,
            'first_name' => 'رضا',
            'last_name' => 'تست',
        ]);

        Auth::forgetGuards();
        $token = $this->postJson('/api/auth/staff/login', [
            'mobile' => '09127770011',
            'password' => 'password-test',
        ])->assertOk()->json('token');

        // Admin role may still carry users.update from seed — force-remove from role for this assertion.
        $roleId = $admin->roles()->value('roles.id');
        if ($roleId && $updateId) {
            \DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $updateId)->delete();
        }
        $createId = Permission::query()->where('name', 'users.create')->value('id');
        if ($roleId && $createId) {
            \DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $createId)->delete();
        }

        Auth::forgetGuards();
        $token = $this->postJson('/api/auth/staff/login', [
            'mobile' => '09127770011',
            'password' => 'password-test',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/admin/users/'.$athlete->id.'/access-cards')
            ->assertForbidden();
        $this->withToken($token)->postJson('/api/admin/users/'.$athlete->id.'/access-card', [
            'card_number' => '44445555',
            'kind' => 'profile',
        ])->assertForbidden();
    }

    private function makeCourse(): Course
    {
        $type = CourseType::query()->create(['name' => 'عمومی-کارت']);
        $field = CourseField::query()->create(['name' => 'شنا-کارت']);
        $level = CourseLevel::query()->create(['name' => 'مبتدی-کارت']);

        return Course::query()->create([
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'دوره تست کارت',
            'gender' => 'male',
            'min_age' => 7,
            'max_age' => 60,
            'registration_from' => '2026-01-01',
            'registration_to' => '2026-12-31',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
            'fee' => 1000,
            'capacity' => 200,
            'sessions_count' => 12,
            'enrollments_count' => 0,
        ]);
    }
}
