<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TYPE user_role ADD VALUE IF NOT EXISTS 'coach'");

        DB::statement("
            DO \$\$ BEGIN
                ALTER TYPE permission_name ADD VALUE 'coach.classes';
            EXCEPTION WHEN duplicate_object THEN NULL;
            END \$\$;
        ");
    }

    public function down(): void
    {
        // PostgreSQL cannot drop enum values safely.
    }
};
