<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case FinanceManager = 'finance_manager';
    case Reporter = 'reporter';
    case User = 'user';
    case Athlete = 'athlete';
    case LaneRenter = 'lane_renter';
    case Coach = 'coach';

    /** @return list<self> */
    public static function members(): array
    {
        return [self::User, self::Athlete];
    }

    public function isMember(): bool
    {
        return in_array($this, self::members(), true);
    }
}
