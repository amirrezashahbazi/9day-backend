<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\CourseCoachAssignment;
use App\Models\CourseEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoachClassController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(
            $actor?->hasRole(UserRole::SuperAdmin)
            || $actor?->hasRole(UserRole::Coach)
            || $actor?->hasAnyPermission([Permission::CoachClasses->value]),
            403
        );

        $rows = CourseCoachAssignment::query()
            ->with(['course.type', 'course.field', 'course.level', 'schedule'])
            ->where('user_id', $actor->id)
            ->orderBy('course_id')
            ->orderBy('course_schedule_id')
            ->get()
            ->groupBy('course_id')
            ->map(function ($items) {
                $course = $items->first()->course;
                $schedules = $items->map(fn (CourseCoachAssignment $row) => [
                    'id' => $row->course_schedule_id,
                    'assignment_id' => $row->id,
                    'weekday' => $row->schedule?->weekday,
                    'starts_at' => $row->schedule?->starts_at,
                    'ends_at' => $row->schedule?->ends_at,
                ])->values();

                return [
                    'course' => [
                        'id' => $course?->id,
                        'title' => $course?->title,
                        'type' => $course?->type?->name,
                        'field' => $course?->field?->name,
                        'level' => $course?->level?->name,
                        'gender' => $course?->gender,
                        'capacity' => $course?->capacity,
                        'sessions_count' => $course?->sessions_count,
                    ],
                    'schedules' => $schedules,
                ];
            })
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function students(Request $request, int $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless(
            $actor?->hasRole(UserRole::SuperAdmin)
            || $actor?->hasRole(UserRole::Coach)
            || $actor?->hasAnyPermission([Permission::CoachClasses->value]),
            403
        );

        $assignment = CourseCoachAssignment::query()
            ->with(['course', 'schedule'])
            ->where('user_id', $actor->id)
            ->where('course_schedule_id', $schedule)
            ->firstOrFail();

        $enrollments = CourseEnrollment::query()
            ->with(['user'])
            ->where('course_id', $assignment->course_id)
            ->where('status', EnrollmentStatus::Active->value)
            ->whereHas('schedules', fn ($query) => $query->where('course_schedules.id', $schedule))
            ->latest('id')
            ->get();

        return response()->json([
            'course' => [
                'id' => $assignment->course?->id,
                'title' => $assignment->course?->title,
            ],
            'schedule' => [
                'id' => $assignment->schedule?->id,
                'weekday' => $assignment->schedule?->weekday,
                'starts_at' => $assignment->schedule?->starts_at,
                'ends_at' => $assignment->schedule?->ends_at,
            ],
            'data' => $enrollments->map(fn (CourseEnrollment $enrollment) => [
                'enrollment_id' => $enrollment->id,
                'sessions_remaining' => $enrollment->sessions_remaining,
                'sessions_total' => $enrollment->sessions_total,
                'user' => (new UserResource($enrollment->user))->resolve(),
            ])->values(),
        ]);
    }
}
