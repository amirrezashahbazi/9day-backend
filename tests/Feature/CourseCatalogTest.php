<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\CourseField;
use App\Models\CourseLevel;
use App\Models\CourseSchedule;
use App\Models\CourseType;
use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_create_list_and_enroll_with_selected_schedules(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $type = CourseType::query()->create(['name' => 'عمومی']);
        $field = CourseField::query()->create(['name' => 'شنا']);
        $level = CourseLevel::query()->create(['name' => 'مبتدی']);

        $course = $this->withToken($token)->postJson('/api/admin/courses', [
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'دوره پرزنت شنبه',
            'fee' => 2_500_000,
            'capacity' => 20,
            'sessions_count' => 12,
            'schedules' => [
                ['weekday' => 'sat', 'starts_at' => '10:00', 'ends_at' => '12:00'],
                ['weekday' => 'sat', 'starts_at' => '16:00', 'ends_at' => '18:00'],
            ],
        ])->assertCreated()->json('course');

        $this->assertSame('دوره پرزنت شنبه', $course['title']);
        $this->assertCount(2, $course['schedules'] ?? []);

        $this->withToken($token)->getJson('/api/admin/courses')
            ->assertOk()
            ->assertJsonFragment(['title' => 'دوره پرزنت شنبه']);

        $scheduleIds = collect($course['schedules'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $athlete = $this->makeAthlete('09125550101');

        $enrollment = $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/enrollments", [
            'course_id' => $course['id'],
            'schedule_ids' => [$scheduleIds[0]],
        ])->assertCreated()->json('enrollment');

        $this->assertSame([$scheduleIds[0]], $enrollment['schedule_ids']);
        $this->assertSame(12, $enrollment['sessions_remaining']);
    }

    public function test_enrollment_rejects_schedule_from_another_course(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $type = CourseType::query()->create(['name' => 'خصوصی']);
        $field = CourseField::query()->create(['name' => 'واترپلو']);
        $level = CourseLevel::query()->create(['name' => 'پیشرفته']);

        $courseA = Course::query()->create([
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'دوره الف',
            'fee' => 1000,
            'capacity' => 10,
            'sessions_count' => 8,
            'enrollments_count' => 0,
        ]);
        $courseB = Course::query()->create([
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'دوره ب',
            'fee' => 1000,
            'capacity' => 10,
            'sessions_count' => 8,
            'enrollments_count' => 0,
        ]);

        $own = CourseSchedule::query()->create([
            'course_id' => $courseA->id,
            'weekday' => 'sun',
            'starts_at' => '09:00:00',
            'ends_at' => '10:00:00',
        ]);
        $foreign = CourseSchedule::query()->create([
            'course_id' => $courseB->id,
            'weekday' => 'mon',
            'starts_at' => '09:00:00',
            'ends_at' => '10:00:00',
        ]);

        $athlete = $this->makeAthlete('09125550102');

        $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/enrollments", [
            'course_id' => $courseA->id,
            'schedule_ids' => [$own->id, $foreign->id],
        ])->assertStatus(422);
    }

    private function makeAthlete(string $mobile): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'status' => UserStatus::Active,
            'first_name' => 'ورزشکار',
            'last_name' => 'تست',
            'access_granted_at' => now(),
            'registration_step' => 7,
            'registration_completed_at' => now(),
            'phone_verified_at' => now(),
        ]);
        $user->syncRoles([UserRole::Athlete]);

        return $user;
    }

    private function staffToken(): string
    {
        return $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk()->json('token');
    }
}
