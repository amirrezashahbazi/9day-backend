<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCourseEnrollmentRequest;
use App\Http\Resources\CourseEnrollmentResource;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Enums\InvoiceServiceType;
use App\Http\Resources\InvoiceResource;
use App\Services\CourseEnrollmentService;
use App\Services\InvoiceIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseEnrollmentController extends Controller
{
    public function index(Request $request, User $user): JsonResponse
    {
        $this->authorizeActor($request->user(), $user);

        $enrollments = CourseEnrollment::query()
            ->with(['course.type', 'course.field', 'course.level', 'course.schedules', 'schedules', 'enrolledBy'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->get();

        return response()->json([
            'data' => CourseEnrollmentResource::collection($enrollments),
            'active' => $enrollments->first(fn (CourseEnrollment $row) => $row->isActive())
                ? new CourseEnrollmentResource($enrollments->first(fn (CourseEnrollment $row) => $row->isActive()))
                : null,
            'user' => [
                'id' => $user->id,
                'access_card_number' => $user->access_card_number,
                'access_card_enrolled_at' => $user->access_card_enrolled_at?->toIso8601String(),
            ],
        ]);
    }

    public function store(
        StoreCourseEnrollmentRequest $request,
        User $user,
        CourseEnrollmentService $enrollments,
        InvoiceIssuer $invoices,
    ): JsonResponse {
        $this->authorizeActor($request->user(), $user);

        $course = Course::query()->findOrFail($request->integer('course_id'));
        $sessions = $request->filled('sessions_total')
            ? $request->integer('sessions_total')
            : null;

        $renewFrom = null;
        if ($request->filled('renew_from_id')) {
            $renewFrom = CourseEnrollment::query()
                ->where('user_id', $user->id)
                ->whereKey($request->integer('renew_from_id'))
                ->firstOrFail();
        }

        $scheduleIds = collect($request->input('schedule_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        try {
            $enrollment = $enrollments->enroll(
                $user,
                $course,
                $sessions,
                $request->user(),
                $renewFrom,
                $scheduleIds === [] ? null : $scheduleIds,
            );

            $service = $renewFrom ? InvoiceServiceType::CourseRenew : InvoiceServiceType::CourseEnroll;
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
            $description = $service->label().' — '.$course->title;
            if ($sessionsCount) {
                $description .= " ({$sessionsCount} جلسه)";
            }
            if ($scheduleLabel !== '') {
                $description .= ' — '.$scheduleLabel;
            }
            $invoice = $invoices->issue(
                $user,
                $service,
                [[
                    'description' => $description,
                    'quantity' => 1,
                    'unit_amount' => (int) $course->fee,
                    'meta' => [
                        'course_id' => $course->id,
                        'enrollment_id' => $enrollment->id,
                        'sessions_total' => $sessionsCount,
                        'schedule_ids' => $enrollment->schedules->pluck('id')->values()->all(),
                        'schedule_label' => $scheduleLabel !== '' ? $scheduleLabel : null,
                    ],
                ]],
                $request->user(),
                $enrollment,
                $request->input('discount_code'),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $message = $renewFrom
            ? 'تمدید دوره ثبت شد و فاکتور پرداخت‌نشده صادر گردید.'
            : 'ثبت‌نام در دوره انجام شد و فاکتور پرداخت‌نشده صادر گردید.';

        return response()->json([
            'message' => $message,
            'enrollment' => new CourseEnrollmentResource($enrollment),
            'invoice' => new InvoiceResource($invoice),
        ], 201);
    }

    private function authorizeActor(?User $actor, User $target): void
    {
        if (! $actor) {
            abort(403);
        }
        if (! $actor->hasRole(UserRole::SuperAdmin) && ! $actor->hasRole(UserRole::Admin)) {
            abort(403, 'دسترسی ندارید.');
        }
        if (! $actor->hasRole(UserRole::SuperAdmin) && $target->hasRole(UserRole::SuperAdmin)) {
            abort(403, 'به این حساب دسترسی ندارید.');
        }
        if ($actor->hasRole(UserRole::Admin) && ! $actor->hasRole(UserRole::SuperAdmin) && ! $target->isMember()) {
            abort(403, 'ادمین فقط می‌تواند کاربران عادی را مدیریت کند.');
        }
    }
}
