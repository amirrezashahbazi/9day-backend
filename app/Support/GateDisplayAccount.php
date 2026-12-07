<?php

namespace App\Support;

use App\Models\User;

final class GateDisplayAccount
{
    public const MOBILE = '09121111111';

    public static function matches(?User $user): bool
    {
        return $user !== null && $user->mobile === self::MOBILE;
    }

    public static function matchesMobile(?string $mobile): bool
    {
        return is_string($mobile) && $mobile === self::MOBILE;
    }
}
