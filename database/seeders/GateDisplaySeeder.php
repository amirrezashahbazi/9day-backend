<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\GateDisplayAccount;
use Illuminate\Database\Seeder;

class GateDisplaySeeder extends Seeder
{
    public const MOBILE = GateDisplayAccount::MOBILE;

    public const PASSWORD = '123456Aa@';

    /** Previous kiosk mobile — migrated when credentials change. */
    private const LEGACY_MOBILE = '09111111111';

    public function run(): void
    {
        $user = User::query()->firstOrNew(['mobile' => self::MOBILE]);

        if (! $user->exists) {
            $legacy = User::query()->where('mobile', self::LEGACY_MOBILE)->first();
            if ($legacy) {
                $user = $legacy;
                $user->mobile = self::MOBILE;
            }
        }

        $user->fill([
            'password' => self::PASSWORD,
            'status' => UserStatus::Active,
            'registration_step' => 7,
            'phone_verified_at' => now(),
            'registration_completed_at' => now(),
            'access_granted_at' => now(),
            'first_name' => 'مانیتور',
            'last_name' => 'تردد',
            'signed_at' => now(),
            'signature_name' => 'مانیتور تردد',
        ]);

        $user->save();
        // Kiosk login only — no staff/system roles or panel permissions.
        $user->syncRoles([]);
        $user->syncPermissions([]);
        $user->tokens()->delete();
    }
}
