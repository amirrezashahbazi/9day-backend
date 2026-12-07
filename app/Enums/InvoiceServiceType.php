<?php

namespace App\Enums;

enum InvoiceServiceType: string
{
    case CourseEnroll = 'course_enroll';
    case CourseRenew = 'course_renew';
    case TimeSlot = 'time_slot';
    case LaneRental = 'lane_rental';

    public function label(): string
    {
        return match ($this) {
            self::CourseEnroll => 'ثبت‌نام در دوره',
            self::CourseRenew => 'تمدید جلسات دوره',
            self::TimeSlot => 'رزرو سانس',
            self::LaneRental => 'اجاره لاین',
        };
    }
}
