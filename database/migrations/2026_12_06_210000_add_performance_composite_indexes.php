<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // Gate hot path: every swipe resolves cards after stripping leading zeros.
        DB::statement("
            CREATE INDEX IF NOT EXISTS users_access_card_canonical_active_index
            ON users ((ltrim(access_card_number, '0')), id DESC)
            WHERE deleted_at IS NULL AND access_card_number IS NOT NULL
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS course_enrollments_active_card_canonical_index
            ON course_enrollments ((ltrim(access_card_number, '0')), id DESC)
            WHERE status = 'active' AND access_card_number IS NOT NULL
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS lane_rentals_card_canonical_index
            ON lane_rentals ((ltrim(access_card_number, '0')), id DESC)
        ");

        // Active enrollment lookup by user (gate + renew) with newest-first.
        DB::statement("
            CREATE INDEX IF NOT EXISTS course_enrollments_active_user_id_index
            ON course_enrollments (user_id, id DESC)
            WHERE status = 'active'
        ");

        // OTP verify: latest unconsumed code for a mobile.
        DB::statement("
            CREATE INDEX IF NOT EXISTS otp_codes_mobile_open_index
            ON otp_codes (mobile, id DESC)
            WHERE consumed_at IS NULL AND deleted_at IS NULL
        ");

        // Transit / access-control admin lists and report search.
        DB::statement("
            CREATE INDEX IF NOT EXISTS gate_transits_created_id_index
            ON gate_transits (created_at DESC, id DESC)
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS gate_transits_allowed_created_id_index
            ON gate_transits (allowed, created_at DESC, id DESC)
        ");
        DB::statement('CREATE INDEX IF NOT EXISTS gate_transits_user_name_trgm_index ON gate_transits USING gin (user_name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS gate_transits_course_title_trgm_index ON gate_transits USING gin (course_title gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS gate_transits_card_number_trgm_index ON gate_transits USING gin (card_number gin_trgm_ops)');
        DB::statement("
            CREATE INDEX IF NOT EXISTS access_control_logs_created_id_index
            ON access_control_logs (created_at DESC, id DESC)
        ");

        // Lane admin search: title / card substring matches.
        DB::statement('CREATE INDEX IF NOT EXISTS lanes_title_trgm_index ON lanes USING gin (title gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS lane_rentals_card_trgm_index ON lane_rentals USING gin (access_card_number gin_trgm_ops)');
        DB::statement("
            CREATE INDEX IF NOT EXISTS lane_rentals_lane_renter_created_index
            ON lane_rentals (lane_id, renter_user_id, created_at DESC)
        ");

        // Course registration window + listing by newest.
        DB::statement("
            CREATE INDEX IF NOT EXISTS courses_registration_window_active_index
            ON courses (registration_from, registration_to, id DESC)
            WHERE deleted_at IS NULL
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS courses_created_active_index
            ON courses (created_at DESC, id DESC)
            WHERE deleted_at IS NULL
        ");

        // Soft-deleted taxonomy lookups used by course forms.
        DB::statement("
            CREATE INDEX IF NOT EXISTS course_types_active_name_index
            ON course_types (name)
            WHERE deleted_at IS NULL
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS course_fields_active_name_index
            ON course_fields (name)
            WHERE deleted_at IS NULL
        ");
        DB::statement("
            CREATE INDEX IF NOT EXISTS course_levels_active_name_index
            ON course_levels (name)
            WHERE deleted_at IS NULL
        ");

    }

    public function down(): void
    {
        foreach ([
            'users_access_card_canonical_active_index',
            'course_enrollments_active_card_canonical_index',
            'lane_rentals_card_canonical_index',
            'course_enrollments_active_user_id_index',
            'otp_codes_mobile_open_index',
            'gate_transits_created_id_index',
            'gate_transits_allowed_created_id_index',
            'gate_transits_user_name_trgm_index',
            'gate_transits_course_title_trgm_index',
            'gate_transits_card_number_trgm_index',
            'access_control_logs_created_id_index',
            'lanes_title_trgm_index',
            'lane_rentals_card_trgm_index',
            'lane_rentals_lane_renter_created_index',
            'courses_registration_window_active_index',
            'courses_created_active_index',
            'course_types_active_name_index',
            'course_fields_active_name_index',
            'course_levels_active_name_index',
        ] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }
    }
};
