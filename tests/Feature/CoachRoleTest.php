<?php

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseField;
use App\Models\CourseLevel;
use App\Models\CourseSchedule;
use App\Models\CourseType;
use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CoachRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_assign_coach_role_with_schedules_and_coach_sees_only_those_students(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk()->json('token');

        $coach = User::factory()->create([
            'mobile' => '09128880001',
            'first_name' => 'مربی',
            'last_name' => 'تست',
            'status' => UserStatus::Active,
        ]);
        $coach->syncRoles([UserRole::Athlete]);

        $type = CourseType::query()->create(['name' => 'عمومی-coach']);
        $field = CourseField::query()->create(['name' => 'شنا-coach']);
        $level = CourseLevel::query()->create(['name' => 'مبتدی-coach']);
        $course = Course::query()->create([
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'شنا مبتدی',
            'fee' => 1000000,
            'capacity' => 20,
            'sessions_count' => 12,
            'enrollments_count' => 0,
        ]);
        $scheduleA = CourseSchedule::query()->create([
            'course_id' => $course->id,
            'weekday' => 'sat',
            'starts_at' => '08:00:00',
            'ends_at' => '09:00:00',
        ]);
        $scheduleB = CourseSchedule::query()->create([
            'course_id' => $course->id,
            'weekday' => 'sun',
            'starts_at' => '10:00:00',
            'ends_at' => '11:00:00',
        ]);

        $this->withToken($token)->putJson('/api/admin/users/'.$coach->id.'/roles', [
            'roles' => ['athlete', 'coach'],
            'password' => 'CoachPass1!',
            'coach_assignments' => [
                ['course_id' => $course->id, 'schedule_ids' => [$scheduleA->id]],
            ],
        ])->assertOk();

        $coach->refresh();
        $this->assertTrue($coach->hasRole(UserRole::Coach));
        $this->assertTrue($coach->hasRole(UserRole::Athlete));
        $this->assertNotNull($coach->password);

        $studentA = User::factory()->create(['mobile' => '09128880002', 'status' => UserStatus::Active]);
        $studentA->syncRoles([UserRole::Athlete]);
        $studentB = User::factory()->create(['mobile' => '09128880003', 'status' => UserStatus::Active]);
        $studentB->syncRoles([UserRole::Athlete]);

        $enrollA = CourseEnrollment::query()->create([
            'user_id' => $studentA->id,
            'course_id' => $course->id,
            'status' => EnrollmentStatus::Active,
            'sessions_total' => 12,
            'sessions_remaining' => 12,
        ]);
        $enrollA->schedules()->sync([$scheduleA->id]);

        $enrollB = CourseEnrollment::query()->create([
            'user_id' => $studentB->id,
            'course_id' => $course->id,
            'status' => EnrollmentStatus::Active,
            'sessions_total' => 12,
            'sessions_remaining' => 10,
        ]);
        $enrollB->schedules()->sync([$scheduleB->id]);

        $coachToken = $this->postJson('/api/auth/staff/login', [
            'mobile' => '09128880001',
            'password' => 'CoachPass1!',
        ])->assertOk()->json('token');

        $this->withToken($coachToken)->getJson('/api/admin/coach/classes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.schedules.0.id', $scheduleA->id);

        $this->withToken($coachToken)->getJson('/api/admin/coach/classes/'.$scheduleA->id.'/students')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $studentA->id);

        $this->withToken($coachToken)->getJson('/api/admin/coach/classes/'.$scheduleB->id.'/students')
            ->assertNotFound();
    }
}
