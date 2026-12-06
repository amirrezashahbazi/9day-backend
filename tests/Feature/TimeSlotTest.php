<?php

namespace Tests\Feature;

use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimeSlotTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_create_update_list_and_bulk_delete_time_slots(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $token = $this->staffToken();

        $created = $this->withToken($token)->postJson('/api/admin/time-slots', [
            'gender' => 'female',
            'starts_at' => '08:00',
            'ends_at' => '09:00',
            'period' => 'morning',
            'fee' => 350_000,
        ])->assertCreated()->json('time_slot');

        $this->assertSame('morning', $created['period']);
        $this->assertSame(350_000, $created['fee']);

        $this->withToken($token)->postJson('/api/admin/time-slots', [
            'gender' => 'female',
            'starts_at' => '08:00',
            'ends_at' => '09:00',
            'period' => 'morning',
            'fee' => 350_000,
        ])->assertStatus(422);

        $updated = $this->withToken($token)->patchJson('/api/admin/time-slots/'.$created['id'], [
            'gender' => 'female',
            'starts_at' => '08:00',
            'ends_at' => '09:30',
            'period' => 'morning',
            'fee' => 400_000,
        ])->assertOk()->json('time_slot');

        $this->assertSame(400_000, $updated['fee']);

        $second = $this->withToken($token)->postJson('/api/admin/time-slots', [
            'gender' => 'male',
            'starts_at' => '14:00',
            'ends_at' => '15:00',
            'period' => 'noon',
            'fee' => 300_000,
        ])->assertCreated()->json('time_slot');

        $this->withToken($token)->getJson('/api/admin/time-slots')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withToken($token)->postJson('/api/admin/time-slots/bulk-delete', [
            'ids' => [$created['id'], $second['id']],
        ])->assertOk()->assertJsonPath('deleted', 2);

        $this->withToken($token)->getJson('/api/admin/time-slots')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    private function staffToken(): string
    {
        return $this->postJson('/api/auth/staff/login', [
            'mobile' => SuperAdminSeeder::MOBILE,
            'password' => SuperAdminSeeder::PASSWORD,
        ])->assertOk()->json('token');
    }
}
