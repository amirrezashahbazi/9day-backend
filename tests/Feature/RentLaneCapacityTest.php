<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class RentLaneCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_renter_sees_students_count_capacity_and_can_remove_members(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $adminToken = $this->staffToken();

        $laneId = $this->withToken($adminToken)->postJson('/api/admin/lanes', [
            'title' => 'لاین ظرفیت',
            'type_name' => 'وارم‌آپ',
            'fee' => 1_000_000,
            'min_people' => 1,
            'max_people' => 10,
        ])->assertCreated()->json('lane.id');

        $rental = $this->withToken($adminToken)->postJson('/api/admin/lane-rentals', [
            'mobile' => '09125550301',
            'first_name' => 'اجاره',
            'last_name' => 'کننده',
            'lane_id' => $laneId,
            'students_count' => 2,
            'sessions_count' => 10,
            'access_card_number' => 'RENT-CAP-1',
        ])->assertCreated()->json('rental');

        $renter = User::query()->where('mobile', '09125550301')->firstOrFail();
        $renterToken = $renter->createToken('test')->plainTextToken;
        Auth::forgetGuards();

        $listed = $this->withToken($renterToken)->getJson('/api/rent/lanes')
            ->assertOk()
            ->assertJsonPath('data.0.students_count', 2)
            ->assertJsonPath('data.0.lane.max_people', 10)
            ->json('data.0');

        $this->assertSame($rental['id'], $listed['id']);

        $member = User::factory()->create([
            'mobile' => '09125550302',
            'first_name' => 'شاگرد',
            'last_name' => 'یک',
        ]);

        $afterAdd = $this->withToken($renterToken)->postJson("/api/rent/lanes/{$rental['id']}/members", [
            'mobile' => $member->mobile,
        ])->assertCreated()->json('rental');

        $this->assertCount(1, $afterAdd['members']);
        $this->assertSame(2, $afterAdd['students_count']);

        $afterRemove = $this->withToken($renterToken)->deleteJson("/api/rent/lanes/{$rental['id']}/members/{$member->id}")
            ->assertOk()
            ->json('rental');

        $this->assertCount(0, $afterRemove['members']);
        $this->assertSame(2, $afterRemove['students_count']);
    }

    private function staffToken(): string
    {
        return $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk()->json('token');
    }
}
