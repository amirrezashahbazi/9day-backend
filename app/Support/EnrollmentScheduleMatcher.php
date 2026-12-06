<?php

namespace App\Support;

use App\Models\CourseEnrollment;
use App\Models\CourseSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class EnrollmentScheduleMatcher
{
    /** @var array<int, string> Carbon dayOfWeek => weekday code */
    private const WEEKDAY_BY_CARBON = [
        0 => 'sun',
        1 => 'mon',
        2 => 'tue',
        3 => 'wed',
        4 => 'thu',
        5 => 'fri',
        6 => 'sat',
    ];

    /**
     * Whether the enrollment may pass the gate at $at (Asia/Tehran wall clock).
     * Empty allowed windows mean the course has no timetable — do not block.
     */
    public function allows(CourseEnrollment $enrollment, ?CarbonImmutable $at = null): bool
    {
        $windows = $this->allowedWindows($enrollment);
        if ($windows->isEmpty()) {
            return true;
        }

        $moment = ($at ?? CarbonImmutable::now('Asia/Tehran'))->timezone('Asia/Tehran');
        $weekday = self::WEEKDAY_BY_CARBON[$moment->dayOfWeek] ?? null;
        if ($weekday === null) {
            return false;
        }

        $grace = max(0, (int) config('services.access_control.schedule_grace_minutes', 10));
        $clock = $moment->format('H:i:s');

        foreach ($windows as $row) {
            if ($row->weekday !== $weekday) {
                continue;
            }

            $start = $this->normalizeTime((string) $row->starts_at);
            $end = $this->normalizeTime((string) $row->ends_at);
            if ($start === null || $end === null) {
                continue;
            }

            $open = CarbonImmutable::parse($moment->toDateString().' '.$start, 'Asia/Tehran')->subMinutes($grace);
            $close = CarbonImmutable::parse($moment->toDateString().' '.$end, 'Asia/Tehran')->addMinutes($grace);
            $probe = CarbonImmutable::parse($moment->toDateString().' '.$clock, 'Asia/Tehran');

            if ($probe->betweenIncluded($open, $close)) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, CourseSchedule> */
    public function allowedWindows(CourseEnrollment $enrollment): Collection
    {
        if (! $enrollment->relationLoaded('schedules')) {
            $enrollment->load('schedules');
        }

        $selected = $enrollment->schedules;
        if ($selected->isNotEmpty()) {
            return $selected;
        }

        if (! $enrollment->relationLoaded('course')) {
            $enrollment->load('course.schedules');
        } elseif ($enrollment->course && ! $enrollment->course->relationLoaded('schedules')) {
            $enrollment->course->load('schedules');
        }

        return $enrollment->course?->schedules ?? collect();
    }

    private function normalizeTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) {
            return null;
        }

        return strlen($value) === 5 ? $value.':00' : $value;
    }
}
