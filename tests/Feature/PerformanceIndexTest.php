<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_gate_and_admin_performance_indexes_exist(): void
    {
        $names = collect(DB::select('SELECT indexname FROM pg_indexes WHERE schemaname = current_schema()'))
            ->pluck('indexname');

        foreach ([
            'users_access_card_canonical_active_index',
            'course_enrollments_active_card_canonical_index',
            'lane_rentals_card_canonical_index',
            'course_enrollments_active_user_id_index',
            'otp_codes_mobile_open_index',
            'gate_transits_created_id_index',
            'gate_transits_allowed_created_id_index',
            'gate_transits_user_name_trgm_index',
            'lanes_title_trgm_index',
            'lane_rentals_card_trgm_index',
            'lane_rentals_lane_renter_created_index',
            'courses_registration_window_active_index',
            'courses_created_active_index',
            'course_types_active_name_index',
            'course_fields_active_name_index',
            'course_levels_active_name_index',
        ] as $index) {
            $this->assertTrue($names->contains($index), "Missing index: {$index}");
        }
    }
}
