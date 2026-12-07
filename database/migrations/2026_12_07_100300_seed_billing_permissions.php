<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $perms = [
            'invoices.view',
            'invoices.manage',
            'discounts.manage',
            'discounts.reports',
        ];

        foreach ($perms as $name) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['created_at' => $now, 'updated_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('name', $perms)->pluck('id', 'name');
        $roles = DB::table('roles')->whereIn('name', ['super_admin', 'admin', 'finance_manager'])->pluck('id', 'name');

        $map = [
            'super_admin' => $perms,
            // کد تخفیف فقط سوپرادمین + افراد مشخص (سهیل)؛ گزارش تخفیف برای محمد/سهیل
            'admin' => ['invoices.view', 'invoices.manage'],
            'finance_manager' => ['invoices.view', 'invoices.manage', 'discounts.reports'],
        ];

        foreach ($map as $role => $names) {
            $roleId = $roles[$role] ?? null;
            if (! $roleId) {
                continue;
            }
            foreach ($names as $name) {
                $permissionId = $ids[$name] ?? null;
                if (! $permissionId) {
                    continue;
                }
                DB::table('permission_role')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $permissionId],
                    ['created_at' => $now, 'updated_at' => $now],
                );
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', [
            'invoices.view',
            'invoices.manage',
            'discounts.manage',
            'discounts.reports',
        ])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
