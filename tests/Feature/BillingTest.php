<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\CourseField;
use App\Models\CourseLevel;
use App\Models\CourseType;
use App\Models\User;
use App\Services\GateTransitService;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_enrollment_issues_unpaid_invoice_and_blocks_gate_until_paid(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();
        $course = $this->makeCourse(1_500_000);
        $athlete = $this->makeAthlete('09125559001', '55559001');

        $created = $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/enrollments", [
            'course_id' => $course->id,
        ])->assertCreated();

        $this->assertNotEmpty($created->json('invoice.number'));
        $this->assertSame('unpaid', $created->json('invoice.status'));
        $this->assertSame(1_500_000, $created->json('invoice.total'));

        $denied = app(GateTransitService::class)->process(['enrollid' => '55559001'], '127.0.0.1');
        $this->assertFalse($denied['allowed']);
        $this->assertSame('unpaid_invoice', $denied['reason']);

        $invoiceId = $created->json('invoice.id');
        $this->withToken($token)->postJson("/api/admin/invoices/{$invoiceId}/pay", [
            'transaction_number' => 'POS-1001',
            'tracking_number' => 'TRK-1001',
            'pos_amount' => 1_500_000,
            'pos_terminal' => 'TERM-1',
        ])->assertOk()->assertJsonPath('invoice.status', 'paid');

        $allowed = app(GateTransitService::class)->process(['enrollid' => '55559001'], '127.0.0.1');
        $this->assertTrue($allowed['allowed']);
        $this->assertSame('allowed', $allowed['reason']);
    }

    public function test_discount_code_reduces_invoice_and_appears_in_report(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $this->withToken($token)->postJson('/api/admin/discount-codes', [
            'code' => 'SAVE10',
            'title' => 'ده درصد',
            'type' => 'percent',
            'value' => 10,
            'is_active' => true,
        ])->assertCreated();

        $course = $this->makeCourse(1_000_000);
        $athlete = $this->makeAthlete('09125559002', '55559002');

        $created = $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/enrollments", [
            'course_id' => $course->id,
            'discount_code' => 'SAVE10',
        ])->assertCreated();

        $this->assertSame(100_000, $created->json('invoice.discount_amount'));
        $this->assertSame(900_000, $created->json('invoice.total'));

        $this->withToken($token)->getJson('/api/admin/reports/discounts')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'SAVE10')
            ->assertJsonPath('data.0.amount', 100_000);
    }

    public function test_discount_code_allowed_mobile_restriction(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $allowedMobile = '09125559010';
        $blockedMobile = '09125559011';

        $allowedAthlete = $this->makeAthlete($allowedMobile, '55559010');
        $blockedAthlete = $this->makeAthlete($blockedMobile, '55559011');

        $this->withToken($token)->postJson('/api/admin/discount-codes', [
            'code' => 'USERONLY',
            'title' => 'کد فقط برای یک نفر',
            'type' => 'percent',
            'value' => 10,
            'allowed_mobile' => $allowedMobile,
            'is_active' => true,
        ])->assertCreated();

        $course = $this->makeCourse(1_000_000);

        // کاربر مجاز باید اجازه بگیرد (کیس مثبت)
        $this->withToken($token)->postJson("/api/admin/users/{$allowedAthlete->id}/enrollments", [
            'course_id' => $course->id,
            'discount_code' => 'USERONLY',
        ])->assertCreated();

        // کاربر غیر مجاز باید خطا بگیرد (کیس منفی)
        $this->withToken($token)->postJson("/api/admin/users/{$blockedAthlete->id}/enrollments", [
            'course_id' => $course->id,
            'discount_code' => 'USERONLY',
        ])->assertStatus(422)->assertJsonPath('message', 'این کد تخفیف برای این کاربر معتبر نیست.');
    }

    public function test_manual_invoice_creates_unpaid_invoice(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $athlete = $this->makeAthlete('09125559020', '55559020');
        $course = $this->makeCourse(2_000_000);

        $created = $this->withToken($token)->postJson('/api/admin/invoices/manual', [
            'user_id' => $athlete->id,
            'service_type' => 'course_enroll',
            'items' => [[
                'description' => 'خصوصی بانوان — شنبه ۰۸:۰۰–۰۹:۰۰',
                'quantity' => 1,
                'unit_amount' => 2_000_000,
                'discount_amount' => 100_000,
                'tax_percent' => 10,
                'course_id' => $course->id,
                'schedule_label' => 'شنبه ۰۸:۰۰–۰۹:۰۰',
            ]],
        ])->assertCreated();

        // 2_000_000 - 100_000 = 1_900_000 + 10% tax = 2_090_000
        $this->assertSame('unpaid', $created->json('invoice.status'));
        $this->assertSame(2_090_000, $created->json('invoice.total'));
        $this->assertSame(100_000, $created->json('invoice.discount_amount'));
        $this->assertSame(190_000, $created->json('invoice.tax_amount'));
    }

    public function test_lane_rental_and_time_slot_issue_invoices(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $laneId = $this->withToken($token)->postJson('/api/admin/lanes', [
            'title' => 'لاین مالی',
            'type_name' => 'طولی',
            'fee' => 2_000_000,
            'min_people' => 1,
            'max_people' => 4,
        ])->assertCreated()->json('lane.id');

        $rental = $this->withToken($token)->postJson('/api/admin/lane-rentals', [
            'mobile' => '09125559003',
            'first_name' => 'اجاره',
            'last_name' => 'مالی',
            'lane_id' => $laneId,
            'students_count' => 2,
            'sessions_count' => 10,
            'access_card_number' => 'LANE-FIN-1',
        ])->assertCreated();

        $this->assertSame('lane_rental', $rental->json('invoice.service_type'));
        $this->assertSame(2_000_000, $rental->json('invoice.total'));

        $slotId = $this->withToken($token)->postJson('/api/admin/time-slots', [
            'gender' => 'female',
            'starts_at' => '07:00',
            'ends_at' => '08:00',
            'period' => 'morning',
            'fee' => 400_000,
        ])->assertCreated()->json('time_slot.id');

        $athlete = $this->makeAthlete('09125559004', '55559004');
        $charge = $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/time-slot-charges", [
            'time_slot_id' => $slotId,
            'sessions_count' => 2,
            'amount' => 400_000,
        ])->assertCreated();

        $this->assertSame('time_slot', $charge->json('invoice.service_type'));
        $this->assertSame(400_000, $charge->json('invoice.total'));

        $this->withToken($token)->getJson('/api/admin/reports/course-finance')->assertOk();
        $this->withToken($token)->getJson('/api/admin/invoices?status=unpaid')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_free_registration_pay_accepts_zero_pos_amount(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();
        $course = $this->makeCourse(2_000_000);
        $athlete = $this->makeAthlete('09125559020', '55559020');

        $created = $this->withToken($token)->postJson("/api/admin/users/{$athlete->id}/enrollments", [
            'course_id' => $course->id,
        ])->assertCreated();

        $invoiceId = $created->json('invoice.id');
        $this->withToken($token)->postJson("/api/admin/invoices/{$invoiceId}/pay", [
            'is_free' => true,
        ])->assertOk()
            ->assertJsonPath('invoice.status', 'paid')
            ->assertJsonPath('invoice.pos_amount', 0)
            ->assertJsonPath('invoice.is_free', true);

        $this->withToken($token)->getJson('/api/admin/reports/course-finance?status=success')
            ->assertOk()
            ->assertJsonFragment(['is_free' => true]);
    }

    private function makeCourse(int $fee): Course
    {
        $type = CourseType::query()->create(['name' => 'عمومی-'.uniqid()]);
        $field = CourseField::query()->create(['name' => 'شنا-'.uniqid()]);
        $level = CourseLevel::query()->create(['name' => 'مبتدی-'.uniqid()]);

        return Course::query()->create([
            'course_type_id' => $type->id,
            'course_field_id' => $field->id,
            'course_level_id' => $level->id,
            'title' => 'دوره مالی',
            'fee' => $fee,
            'capacity' => 30,
            'sessions_count' => 8,
            'enrollments_count' => 0,
        ]);
    }

    private function makeAthlete(string $mobile, string $card): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'status' => UserStatus::Active,
            'first_name' => 'ورزشکار',
            'last_name' => 'مالی',
            'access_card_number' => $card,
            'access_card_enrolled_at' => now(),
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
