<?php

namespace App\Services;

use App\Enums\InvoiceServiceType;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Invoice;
use App\Models\User;

class CourseEnrollmentBilling
{
    public function __construct(private InvoiceIssuer $invoices)
    {
    }

    public function issueForEnrollment(
        User $account,
        Course $course,
        CourseEnrollment $enrollment,
        bool $isRenew,
        ?User $actor = null,
        ?string $discountCode = null,
        ?int $unitAmountOverride = null,
        ?string $descriptionOverride = null,
    ): Invoice {
        $service = $isRenew ? InvoiceServiceType::CourseRenew : InvoiceServiceType::CourseEnroll;
        $sessionsCount = (int) $enrollment->sessions_total;
        $enrollment->loadMissing('schedules');
        $scheduleLabel = $enrollment->schedules
            ->map(function ($row) {
                $days = [
                    'sat' => 'شنبه', 'sun' => 'یکشنبه', 'mon' => 'دوشنبه', 'tue' => 'سه‌شنبه',
                    'wed' => 'چهارشنبه', 'thu' => 'پنجشنبه', 'fri' => 'جمعه',
                ];
                $day = $days[$row->weekday] ?? $row->weekday;
                $start = substr((string) $row->starts_at, 0, 5);
                $end = substr((string) $row->ends_at, 0, 5);

                return "{$day} {$start}–{$end}";
            })
            ->filter()
            ->implode(' | ');

        $description = $descriptionOverride ?: ($service->label().' — '.$course->title);
        if (! $descriptionOverride && $sessionsCount) {
            $description .= " ({$sessionsCount} جلسه)";
        }
        if (! $descriptionOverride && $scheduleLabel !== '') {
            $description .= ' — '.$scheduleLabel;
        }

        return $this->invoices->issue(
            $account,
            $service,
            [[
                'description' => $description,
                'quantity' => 1,
                'unit_amount' => $unitAmountOverride ?? (int) $course->fee,
                'meta' => [
                    'course_id' => $course->id,
                    'enrollment_id' => $enrollment->id,
                    'sessions_total' => $sessionsCount,
                    'schedule_ids' => $enrollment->schedules->pluck('id')->values()->all(),
                    'schedule_label' => $scheduleLabel !== '' ? $scheduleLabel : null,
                ],
            ]],
            $actor,
            $enrollment,
            $discountCode,
        );
    }

    public function issueForSessionTopUp(
        User $account,
        Course $course,
        CourseEnrollment $enrollment,
        int $addedSessions,
        ?User $actor = null,
    ): Invoice {
        $unit = (int) max(0, floor(((int) $course->fee) * $addedSessions / max(1, (int) $course->sessions_count)));
        $description = 'افزایش جلسات — '.$course->title.' (+'.$addedSessions.' جلسه)';

        return $this->invoices->issue(
            $account,
            InvoiceServiceType::CourseRenew,
            [[
                'description' => $description,
                'quantity' => 1,
                'unit_amount' => $unit,
                'meta' => [
                    'course_id' => $course->id,
                    'enrollment_id' => $enrollment->id,
                    'added_sessions' => $addedSessions,
                    'top_up' => true,
                ],
            ]],
            $actor,
            $enrollment,
        );
    }
}
