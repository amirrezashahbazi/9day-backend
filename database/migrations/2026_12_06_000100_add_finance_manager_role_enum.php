<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TYPE user_role ADD VALUE IF NOT EXISTS 'finance_manager'");
    }

    public function down(): void
    {
        // PostgreSQL cannot drop an enum value safely.
    }
};
