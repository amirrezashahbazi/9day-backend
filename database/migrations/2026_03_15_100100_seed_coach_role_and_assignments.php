<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        if (! DB::table('permissions')->where('name', Permission::CoachClasses->value)->exists()) {
            DB::statement(
                'INSERT INTO permissions (name, created_at, updated_at) VALUES (?::permission_name, ?, ?)',
                [Permission::CoachClasses->value, $now, $now],
            );
        }

        if (! DB::table('roles')->where('name', UserRole::Coach->value)->exists()) {
            DB::statement(
                'INSERT INTO roles (name, created_at, updated_at) VALUES (?::user_role, ?, ?)',
                [UserRole::Coach->value, $now, $now],
            );
        }

        $roleId = DB::table('roles')->where('name', UserRole::Coach->value)->value('id');
        foreach ([Permission::PanelAccess->value, Permission::CoachClasses->value] as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->value('id');
            if (! $roleId || ! $permissionId) {
                continue;
            }
            $exists = DB::table('permission_role')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('permission_role')->insert([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::create('course_coach_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->foreignId('course_schedule_id')->constrained('course_schedules')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'course_schedule_id']);
            $table->index(['user_id', 'course_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_coach_assignments');

        $roleId = DB::table('roles')->where('name', UserRole::Coach->value)->value('id');
        if ($roleId) {
            DB::table('permission_role')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }

        DB::table('permissions')->where('name', Permission::CoachClasses->value)->delete();
    }
};
