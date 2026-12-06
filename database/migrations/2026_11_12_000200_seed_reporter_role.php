<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        if (! DB::table('roles')->where('name', UserRole::Reporter->value)->exists()) {
            DB::statement(
                'INSERT INTO roles (name, created_at, updated_at) VALUES (?::user_role, ?, ?)',
                [UserRole::Reporter->value, $now, $now],
            );
        }

        $roleId = DB::table('roles')->where('name', UserRole::Reporter->value)->value('id');
        if (! $roleId) {
            return;
        }

        foreach ([Permission::PanelAccess, Permission::ReportsView, Permission::CoursesView] as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission->value)->value('id');
            if (! $permissionId) {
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
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'reporter')->value('id');
        if (! $roleId) {
            return;
        }
        DB::table('permission_role')->where('role_id', $roleId)->delete();
        DB::table('role_user')->where('role_id', $roleId)->delete();
        DB::table('roles')->where('id', $roleId)->delete();
    }
};
