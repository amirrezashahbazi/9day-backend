<?php

namespace App\Enums;

enum GateTransitReason: string
{
    case Allowed = 'allowed';
    case UnknownCard = 'unknown_card';
    case UserBlocked = 'user_blocked';
    case NoEnrollment = 'no_enrollment';
    case Exhausted = 'exhausted';
    case OutsideSchedule = 'outside_schedule';
    case UnpaidInvoice = 'unpaid_invoice';
    case RecentSwipe = 'recent_swipe';
}
