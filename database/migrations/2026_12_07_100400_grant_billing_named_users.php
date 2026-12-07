<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $permissionIds = DB::table('permissions')
            ->whereIn('name', ['discounts.manage', 'discounts.reports', 'invoices.view', 'invoices.manage'])
            ->pluck('id', 'name');

        $grant = function (string $first, string $last, array $names) use ($permissionIds, $now): void {
            $userIds = DB::table('users')
                ->where('first_name', $first)
                ->where('last_name', $last)
                ->pluck('id');

            foreach ($userIds as $userId) {
                foreach ($names as $name) {
                    $permissionId = $permissionIds[$name] ?? null;
                    if (! $permissionId) {
                        continue;
                    }
                    DB::table('permission_user')->updateOrInsert(
                        ['user_id' => $userId, 'permission_id' => $permissionId],
                        ['created_at' => $now, 'updated_at' => $now],
                    );
                }
            }
        };

        // سهیل صالحی: مدیریت کد تخفیف + گزارش
        $grant('سهیل', 'صالحی', ['discounts.manage', 'discounts.reports', 'invoices.view']);
        // محمد صالحی: گزارش کد تخفیف (+ مشاهده صورتحساب برای هماهنگی مالی)
        $grant('محمد', 'صالحی', ['discounts.reports', 'invoices.view']);
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('name', ['discounts.manage', 'discounts.reports', 'invoices.view'])
            ->pluck('id');
        $userIds = DB::table('users')
            ->where(function ($q) {
                $q->where(function ($inner) {
                    $inner->where('first_name', 'سهیل')->where('last_name', 'صالحی');
                })->orWhere(function ($inner) {
                    $inner->where('first_name', 'محمد')->where('last_name', 'صالحی');
                });
            })
            ->pluck('id');

        if ($permissionIds->isEmpty() || $userIds->isEmpty()) {
            return;
        }

        DB::table('permission_user')
            ->whereIn('user_id', $userIds)
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }
};
