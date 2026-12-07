<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Events\AccessControlLogReceived;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EnrollAccessCardRequest;
use App\Http\Resources\UserResource;
use App\Models\AccessControlLog;
use App\Models\CourseEnrollment;
use App\Models\LaneRental;
use App\Models\TimeSlotCharge;
use App\Models\User;
use App\Services\AccessControlDeviceClient;
use App\Support\AccessControlPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessCardController extends Controller
{
    public function index(Request $request, User $user): JsonResponse
    {
        if ($user->hasRole(UserRole::SuperAdmin)) {
            abort(403, 'به این حساب دسترسی ندارید.');
        }

        $items = [];

        $items[] = [
            'key' => 'profile',
            'kind' => 'profile',
            'target_id' => null,
            'title' => 'کارت اصلی پرونده',
            'subtitle' => 'برای سانس‌ها و تردد عمومی',
            'access_card_number' => $user->access_card_number,
            'sessions_remaining' => null,
            'sessions_total' => null,
            'status' => $user->access_card_number ? 'assigned' : 'empty',
            'enrolled_at' => $user->access_card_enrolled_at?->toIso8601String(),
            'editable' => true,
        ];

        $enrollments = CourseEnrollment::query()
            ->with(['course', 'schedules'])
            ->where('user_id', $user->id)
            ->where('status', EnrollmentStatus::Active->value)
            ->orderByDesc('id')
            ->get();

        foreach ($enrollments as $enrollment) {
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

            $items[] = [
                'key' => 'course_enrollment:'.$enrollment->id,
                'kind' => 'course_enrollment',
                'target_id' => $enrollment->id,
                'title' => $enrollment->course?->title ?: 'دوره',
                'subtitle' => $scheduleLabel !== '' ? $scheduleLabel : 'دوره فعال',
                'access_card_number' => $enrollment->access_card_number ?: $user->access_card_number,
                'sessions_remaining' => (int) $enrollment->sessions_remaining,
                'sessions_total' => (int) $enrollment->sessions_total,
                'status' => $enrollment->status?->value,
                'enrolled_at' => $enrollment->activated_at?->toIso8601String(),
                'editable' => true,
            ];
        }

        $rentals = LaneRental::query()
            ->with('lane')
            ->where('renter_user_id', $user->id)
            ->where('sessions_remaining', '>', 0)
            ->orderByDesc('id')
            ->get();

        foreach ($rentals as $rental) {
            $items[] = [
                'key' => 'lane_rental:'.$rental->id,
                'kind' => 'lane_rental',
                'target_id' => $rental->id,
                'title' => $rental->lane?->title ?: 'اجاره لاین',
                'subtitle' => 'اجاره لاین',
                'access_card_number' => $rental->access_card_number,
                'sessions_remaining' => (int) $rental->sessions_remaining,
                'sessions_total' => (int) $rental->sessions_total,
                'status' => 'active',
                'enrolled_at' => $rental->created_at?->toIso8601String(),
                'editable' => true,
            ];
        }

        $charges = TimeSlotCharge::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($charges as $charge) {
            $label = $charge->slot_label ?: 'سانس';
            $time = trim(collect([
                is_string($charge->starts_at) ? substr($charge->starts_at, 0, 5) : null,
                is_string($charge->ends_at) ? substr($charge->ends_at, 0, 5) : null,
            ])->filter()->implode('–'));

            $items[] = [
                'key' => 'time_slot:'.$charge->id,
                'kind' => 'time_slot',
                'target_id' => $charge->id,
                'title' => $label,
                'subtitle' => $time !== '' ? 'سانس '.$time : 'سانس اختصاصی',
                'access_card_number' => $user->access_card_number,
                'sessions_remaining' => null,
                'sessions_total' => (int) $charge->sessions_count,
                'status' => 'linked_profile',
                'enrolled_at' => $charge->created_at?->toIso8601String(),
                'editable' => true,
            ];
        }

        return response()->json([
            'user' => new UserResource($user->loadMissing(['roles.permissions', 'permissions', 'province', 'city', 'district', 'introducer'])),
            'data' => $items,
        ]);
    }

    public function enroll(EnrollAccessCardRequest $request, User $user, AccessControlDeviceClient $device): JsonResponse
    {
        if ($user->hasRole(UserRole::SuperAdmin)) {
            abort(403, 'به این حساب دسترسی ندارید.');
        }

        $cardNumber = $request->string('card_number')->toString();
        $kind = $request->string('kind')->toString() ?: 'profile';
        $targetId = $request->filled('target_id') ? $request->integer('target_id') : null;

        if ($this->cardTakenByOther($cardNumber, $user->id, $kind, $targetId)) {
            return response()->json([
                'message' => 'این شماره کارت برای کاربر دیگری ثبت شده است.',
                'errors' => ['card_number' => ['این شماره کارت برای کاربر دیگری ثبت شده است.']],
            ], 422);
        }

        if (! $user->first_name && ! $user->last_name) {
            return response()->json([
                'message' => 'ابتدا نام و نام خانوادگی کاربر را تکمیل کنید.',
            ], 422);
        }

        $enrollment = null;
        $rental = null;

        if ($kind === 'course_enrollment') {
            $enrollment = CourseEnrollment::query()
                ->whereKey($targetId)
                ->where('user_id', $user->id)
                ->where('status', EnrollmentStatus::Active->value)
                ->firstOrFail();
        } elseif ($kind === 'lane_rental') {
            $rental = LaneRental::query()
                ->whereKey($targetId)
                ->where('renter_user_id', $user->id)
                ->firstOrFail();
        } elseif ($kind === 'time_slot') {
            TimeSlotCharge::query()
                ->whereKey($targetId)
                ->where('user_id', $user->id)
                ->firstOrFail();
        } elseif ($kind !== 'profile') {
            return response()->json(['message' => 'نوع کارت معتبر نیست.'], 422);
        }

        $previousCard = $user->access_card_number;
        $result = $device->setUserInfo($user, $cardNumber);
        $this->storeDeviceResponseLog($request, $user, $cardNumber, $result);

        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'device_status' => $result['status'],
                'device_body' => $result['body'],
            ], 502);
        }

        if ($enrollment) {
            $enrollment->forceFill(['access_card_number' => $cardNumber])->save();
        }

        if ($rental) {
            $rental->forceFill(['access_card_number' => $cardNumber])->save();
        }

        $user->forceFill([
            'access_card_number' => $cardNumber,
            'access_card_enrolled_at' => now(),
        ])->save();

        // Keep active course rows that shared the previous/main card in sync.
        if (in_array($kind, ['profile', 'time_slot'], true)) {
            CourseEnrollment::query()
                ->where('user_id', $user->id)
                ->where('status', EnrollmentStatus::Active->value)
                ->where(function ($query) use ($previousCard) {
                    $query->whereNull('access_card_number');
                    if (is_string($previousCard) && $previousCard !== '') {
                        $query->orWhere('access_card_number', $previousCard);
                    }
                })
                ->update(['access_card_number' => $cardNumber]);
        }

        $user->loadMissing(['roles.permissions', 'permissions', 'province', 'city', 'district', 'introducer']);

        return response()->json([
            'message' => $result['message'],
            'user' => new UserResource($user),
            'device_status' => $result['status'],
            'device_body' => $result['body'],
        ]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->hasRole(UserRole::SuperAdmin)) {
            abort(403, 'به این حساب دسترسی ندارید.');
        }

        $data = $request->validate([
            'kind' => ['required', 'string', 'in:profile,course_enrollment,lane_rental,time_slot'],
            'target_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'kind.required' => 'نوع کارت مشخص نیست.',
            'kind.in' => 'نوع کارت معتبر نیست.',
        ]);

        $kind = $data['kind'];
        $targetId = isset($data['target_id']) ? (int) $data['target_id'] : null;
        $clearedCard = null;

        if ($kind === 'course_enrollment') {
            $enrollment = CourseEnrollment::query()
                ->whereKey($targetId)
                ->where('user_id', $user->id)
                ->firstOrFail();
            $clearedCard = $enrollment->access_card_number;
            $enrollment->forceFill(['access_card_number' => null])->save();
        } elseif ($kind === 'lane_rental') {
            $rental = LaneRental::query()
                ->whereKey($targetId)
                ->where('renter_user_id', $user->id)
                ->firstOrFail();
            $clearedCard = $rental->access_card_number;
            $rental->forceFill(['access_card_number' => null])->save();
        } elseif (in_array($kind, ['profile', 'time_slot'], true)) {
            $clearedCard = $user->access_card_number;
            $user->forceFill([
                'access_card_number' => null,
                'access_card_enrolled_at' => null,
            ])->save();

            // Drop the same number from active enrollments so gate no longer resolves this card.
            if (is_string($clearedCard) && $clearedCard !== '') {
                CourseEnrollment::query()
                    ->where('user_id', $user->id)
                    ->where('status', EnrollmentStatus::Active->value)
                    ->where('access_card_number', $clearedCard)
                    ->update(['access_card_number' => null]);
            }
        } else {
            return response()->json(['message' => 'نوع کارت معتبر نیست.'], 422);
        }

        $user->loadMissing(['roles.permissions', 'permissions', 'province', 'city', 'district', 'introducer']);

        return response()->json([
            'message' => 'کارت از کاربر حذف شد و دیگر برای تردد معتبر نیست.',
            'user' => new UserResource($user),
            'cleared_card' => $clearedCard,
        ]);
    }

    private function cardTakenByOther(string $cardNumber, int $userId, string $kind, ?int $targetId): bool
    {
        $canonical = AccessControlPayload::canonicalCard($cardNumber);
        if ($canonical === '0') {
            return false;
        }

        $otherUser = User::query()
            ->whereKeyNot($userId)
            ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
            ->exists();
        if ($otherUser) {
            return true;
        }

        $otherEnrollment = CourseEnrollment::query()
            ->where('status', EnrollmentStatus::Active->value)
            ->where('user_id', '!=', $userId)
            ->when($kind === 'course_enrollment' && $targetId, fn ($q) => $q->whereKeyNot($targetId))
            ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
            ->exists();
        if ($otherEnrollment) {
            return true;
        }

        return LaneRental::query()
            ->where('renter_user_id', '!=', $userId)
            ->when($kind === 'lane_rental' && $targetId, fn ($q) => $q->whereKeyNot($targetId))
            ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
            ->exists();
    }

    /**
     * @param  array{ok: bool, message: string, status: int|null, body: mixed}  $result
     */
    private function storeDeviceResponseLog(Request $request, User $user, string $cardNumber, array $result): void
    {
        $name = trim(collect([$user->first_name, $user->last_name])->filter()->implode(' '));

        $log = AccessControlLog::query()->create([
            'payload' => [
                'source' => 'set_user_info',
                'user_id' => $user->id,
                'card_number' => $cardNumber,
                'ok' => $result['ok'],
                'message' => $result['message'],
                'device_status' => $result['status'],
                'device_body' => $result['body'],
                'resolved' => [
                    'card_number' => $cardNumber,
                    'user_name' => $name !== '' ? $name : $user->mobile,
                    'user_id' => $user->id,
                ],
            ],
            'source_ip' => $request->ip(),
        ]);

        event(new AccessControlLogReceived($log));
    }
}
