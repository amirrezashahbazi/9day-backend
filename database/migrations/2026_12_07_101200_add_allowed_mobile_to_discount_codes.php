<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table) {
            $table->string('allowed_mobile', 11)->nullable()->after('applies_to');
            $table->index('allowed_mobile', 'discount_codes_allowed_mobile_index');
        });
    }

    public function down(): void
    {
        Schema::table('discount_codes', function (Blueprint $table) {
            $table->dropIndex('discount_codes_allowed_mobile_index');
            $table->dropColumn('allowed_mobile');
        });
    }
};

