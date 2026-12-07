<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCourseEnrollmentRequest;
use App\Http\Resources\CourseEnrollmentResource;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Http\Resources\InvoiceResource;
use App\Services\CourseEnrollmentBilling;
use App\Services\CourseEnrollmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        CourseEnrollmentBilling $billing,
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
            [$enrollment, $invoice] = DB::transaction(function () use (
                $enrollments,
                $billing,
                $user,
                $course,
                $sessions,
                $request,
                $renewFrom,
                $scheduleIds,
            ) {
                $enrollment = $enrollments->enroll(
                    $user,
                    $course,
                    $sessions,
                    $request->user(),
                    $renewFrom,
                    $scheduleIds === [] ? null : $scheduleIds,
                );

                $invoice = $billing->issueForEnrollment(
                    $user,
                    $course,
                    $enrollment,
                    (bool) $renewFrom,
                    $request->user(),
                    $request->input('discount_code'),
                );

                return [$enrollment, $invoice];
            });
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

    public function addSessions(Request $request, User $user, CourseEnrollmentBilling $billing): JsonResponse
    {
        $this->authorizeActor($request->user(), $user);

        $data = $request->validate([
            'enrollment_id' => ['required', 'integer', 'exists:course_enrollments,id'],
            'sessions' => ['required', 'integer', 'min:1', 'max:500'],
        ], [
            'sessions.min' => 'تعداد جلسات حداقل ۱ است.',
        ]);

        $enrollment = CourseEnrollment::query()
            ->with('course')
            ->where('user_id', $user->id)
            ->whereKey($data['enrollment_id'])
            ->firstOrFail();

        if ($enrollment->status !== EnrollmentStatus::Active) {
            return response()->json(['message' => 'فقط برای دوره فعال می‌توان جلسه اضافه کرد.'], 422);
        }

        $added = (int) $data['sessions'];
        $enrollment->forceFill([
            'sessions_total' => (int) $enrollment->sessions_total + $added,
            'sessions_remaining' => (int) $enrollment->sessions_remaining + $added,
        ])->save();

        try {
            $invoice = $billing->issueForSessionTopUp(
                $user,
                $enrollment->course,
                $enrollment->fresh(['schedules', 'course']),
                $added,
                $request->user(),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => 'جلسات اضافه شد و فاکتور پرداخت‌نشده صادر گردید.',
            'enrollment' => new CourseEnrollmentResource($enrollment->fresh(['course.type', 'course.field', 'course.level', 'course.schedules', 'schedules', 'enrolledBy'])),
            'invoice' => new InvoiceResource($invoice),
        ]);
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
