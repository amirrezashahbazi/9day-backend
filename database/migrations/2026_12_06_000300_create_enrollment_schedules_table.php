<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('course_enrollments')->cascadeOnDelete();
            $table->foreignId('course_schedule_id')->constrained('course_schedules')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['enrollment_id', 'course_schedule_id']);
            $table->index('course_schedule_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_schedules');
    }
};
