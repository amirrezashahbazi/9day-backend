<?php

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\GateTransitReason;
use App\Enums\UserStatus;
use App\Models\AccessControlLog;
use App\Models\CourseEnrollment;
use App\Models\GateTransit;
use App\Models\LaneRental;
use App\Models\User;
use App\Support\AccessControlPayload;
use App\Support\EnrollmentScheduleMatcher;
use Illuminate\Support\Facades\DB;

class GateTransitService
{
    /**
     * Process one access-control swipe with atomic remaining-session update.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   log: AccessControlLog,
     *   transit: GateTransit,
     *   allowed: bool,
     *   reason: string,
     *   user_name: ?string,
     *   card_number: ?string,
     *   course_title: ?string,
     *   sessions_remaining: ?int,
     *   user_id: ?int,
     *   enrollment_id: ?int,
     *   course_id: ?int
     * }
     */
    public function process(array $payload, ?string $sourceIp = null): array
    {
        $resolved = AccessControlPayload::resolve($payload);
        $cardNumber = $resolved['card_number'] ?? null;
        $userId = $resolved['user_id'] ?? null;
        $userName = $resolved['user_name'] ?? null;

        return DB::transaction(function () use ($payload, $sourceIp, $cardNumber, $userId, $userName, $resolved) {
            $user = null;
            if ($userId) {
                $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            }
            if (! $user && is_string($cardNumber) && $cardNumber !== '') {
                $user = User::query()
                    ->where('access_card_number', $cardNumber)
                    ->lockForUpdate()
                    ->first();
            }
            if (! $user && is_string($cardNumber) && $cardNumber !== '') {
                $canonical = AccessControlPayload::canonicalCard($cardNumber);
                if ($canonical !== '0') {
                    $user = User::query()
                        ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();
                }
            }

            // A card can be issued first for a lane rental and later pushed to the
            // device for a course. Leading zeros also make two stored numbers look
            // like one card, and the newest row may be the person without a course.
            // The active course on this card wins over that older rental.
            $courseHolder = $this->userWithActiveCourse($cardNumber);
            if ($courseHolder) {
                $user = $courseHolder;
            }

            if ($user) {
                $name = trim(collect([$user->first_name, $user->last_name])->filter()->implode(' '));
                $userName = $name !== '' ? $name : $user->mobile;
                $cardNumber = $cardNumber ?: $user->access_card_number;
            }

            $allowed = false;
            $reason = GateTransitReason::UnknownCard;
            $enrollment = null;
            $sessionsRemainingAfter = null;
            $courseTitle = null;

            if ($user && $user->status === UserStatus::Blocked) {
                $reason = GateTransitReason::UserBlocked;
            } elseif ($user && app(InvoiceIssuer::class)->userHasBlockingInvoice($user->id)) {
                $reason = GateTransitReason::UnpaidInvoice;
                $enrollment = CourseEnrollment::query()
                    ->with('course')
                    ->where('user_id', $user->id)
                    ->where('status', EnrollmentStatus::Active->value)
                    ->orderByDesc('id')
                    ->first();
                $courseTitle = $enrollment?->course?->title;
                $sessionsRemainingAfter = $enrollment ? (int) $enrollment->sessions_remaining : null;
            } else {
                if ($user) {
                    $enrollment = CourseEnrollment::query()
                        ->with(['course.schedules', 'schedules'])
                        ->where('user_id', $user->id)
                        ->where('status', EnrollmentStatus::Active->value)
                        ->lockForUpdate()
                        ->orderByDesc('id')
                        ->first();
                }

                if (! $enrollment) {
                    if ($this->hasRecentAllowedSwipe($user?->id, $cardNumber)) {
                        $reason = GateTransitReason::RecentSwipe;
                        $sessionsRemainingAfter = null;
                    } else {
                        $rental = $this->consumeLaneRental($cardNumber);
                        if ($rental === null) {
                            $reason = $user ? GateTransitReason::NoEnrollment : GateTransitReason::UnknownCard;
                        } else {
                            $allowed = $rental['allowed'];
                            $reason = $rental['reason'];
                            $sessionsRemainingAfter = $rental['sessions_remaining'];
                            $courseTitle = $rental['title'];
                            if ($rental['user']) {
                                $user = $rental['user'];
                                $userName = $rental['user_name'] ?: $userName;
                                $cardNumber = $cardNumber ?: $user->access_card_number;
                            }
                        }
                    }
                } elseif ($enrollment->sessions_remaining < 1) {
                    $enrollment->forceFill([
                        'status' => EnrollmentStatus::Exhausted,
                        'closed_at' => now(),
                    ])->save();
                    $reason = GateTransitReason::Exhausted;
                    $courseTitle = $enrollment->course?->title;
                    $sessionsRemainingAfter = 0;
                } elseif (! app(EnrollmentScheduleMatcher::class)->allows($enrollment)) {
                    // Outside the athlete's selected weekday/time windows — do not burn a session.
                    $reason = GateTransitReason::OutsideSchedule;
                    $courseTitle = $enrollment->course?->title;
                    $sessionsRemainingAfter = (int) $enrollment->sessions_remaining;
                } elseif ($this->hasRecentAllowedSwipe($user?->id, $cardNumber)) {
                    // Double-tap protection (e.g. young children): no session burn, no transit row.
                    $reason = GateTransitReason::RecentSwipe;
                    $courseTitle = $enrollment->course?->title;
                    $sessionsRemainingAfter = (int) $enrollment->sessions_remaining;
                } else {
                    // Atomic conditional decrement — refuse if another request already consumed last session.
                    $affected = CourseEnrollment::query()
                        ->whereKey($enrollment->id)
                        ->where('status', EnrollmentStatus::Active->value)
                        ->where('sessions_remaining', '>', 0)
                        ->update([
                            'sessions_remaining' => DB::raw('sessions_remaining - 1'),
                            'updated_at' => now(),
                        ]);

                    if ($affected !== 1) {
                        $enrollment->refresh();
                        $reason = GateTransitReason::Exhausted;
                        $courseTitle = $enrollment->relationLoaded('course')
                            ? $enrollment->course?->title
                            : CourseEnrollment::query()->with('course')->find($enrollment->id)?->course?->title;
                        $sessionsRemainingAfter = (int) $enrollment->sessions_remaining;
                    } else {
                        $enrollment->refresh();
                        if ($enrollment->sessions_remaining === 0) {
                            $enrollment->forceFill([
                                'status' => EnrollmentStatus::Exhausted,
                                'closed_at' => now(),
                            ])->save();
                        }

                        if (! $enrollment->relationLoaded('course')) {
                            $enrollment->load('course');
                        }

                        $allowed = true;
                        $reason = GateTransitReason::Allowed;
                        $sessionsRemainingAfter = (int) $enrollment->sessions_remaining;
                        $courseTitle = $enrollment->course?->title;
                    }
                }

                if ($enrollment && ! $enrollment->relationLoaded('course')) {
                    $enrollment->load('course');
                    $courseTitle = $courseTitle ?: $enrollment->course?->title;
                }
            }

            $payload['resolved'] = array_merge($resolved, [
                'user_id' => $user?->id,
                'user_name' => $userName,
                'card_number' => $cardNumber,
                'allowed' => $allowed,
                'reason' => $reason->value,
                'course_title' => $courseTitle,
                'sessions_remaining' => $sessionsRemainingAfter,
                'enrollment_id' => $enrollment?->id,
                'course_id' => $enrollment?->course_id,
            ]);

            $log = AccessControlLog::query()->create([
                'payload' => $payload,
                'source_ip' => $sourceIp,
            ]);

            // Cooldown repeats: show on monitor via log, but do not create a transit record.
            $transit = null;
            if ($reason !== GateTransitReason::RecentSwipe) {
                $transit = GateTransit::query()->create([
                    'user_id' => $user?->id,
                    'enrollment_id' => $enrollment?->id,
                    'course_id' => $enrollment?->course_id,
                    'access_control_log_id' => $log->id,
                    'card_number' => $cardNumber,
                    'allowed' => $allowed,
                    'reason' => $reason,
                    'sessions_remaining_after' => $sessionsRemainingAfter,
                    'course_title' => $courseTitle,
                    'user_name' => $userName,
                    'source_ip' => $sourceIp,
                ]);
            }

            return [
                'log' => $log,
                'transit' => $transit,
                'allowed' => $allowed,
                'reason' => $reason->value,
                'user_name' => $userName,
                'card_number' => $cardNumber,
                'course_title' => $courseTitle,
                'sessions_remaining' => $sessionsRemainingAfter,
                'user_id' => $user?->id,
                'enrollment_id' => $enrollment?->id,
                'course_id' => $enrollment?->course_id,
            ];
        });
    }

    private function hasRecentAllowedSwipe(?int $userId, ?string $cardNumber): bool
    {
        $minutes = max(1, (int) config('services.access_control.swipe_cooldown_minutes', 5));
        $since = now()->subMinutes($minutes);

        $query = GateTransit::query()
            ->where('allowed', true)
            ->where('created_at', '>=', $since);

        if ($userId) {
            $query->where('user_id', $userId);
        } elseif (is_string($cardNumber) && $cardNumber !== '') {
            $canonical = AccessControlPayload::canonicalCard($cardNumber);
            if ($canonical === '0') {
                return false;
            }
            $query->whereRaw("ltrim(card_number, '0') = ?", [$canonical]);
        } else {
            return false;
        }

        return $query->exists();
    }

    /**
     * The person this card was last assigned to for a course, even if a newer
     * user row shares the same number after leading zeros are stripped.
     */
    private function userWithActiveCourse(?string $cardNumber): ?User
    {
        if (! is_string($cardNumber) || $cardNumber === '') {
            return null;
        }

        $canonical = AccessControlPayload::canonicalCard($cardNumber);
        if ($canonical === '0') {
            return null;
        }

        $userId = CourseEnrollment::query()
            ->where('status', EnrollmentStatus::Active->value)
            ->where(function ($query) use ($canonical) {
                $query->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
                    ->orWhereIn('user_id', function ($inner) use ($canonical) {
                        $inner->select('id')
                            ->from('users')
                            ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
                            ->whereNull('deleted_at');
                    });
            })
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('user_id');

        if (! $userId) {
            return null;
        }

        return User::query()->whereKey($userId)->lockForUpdate()->first();
    }

    /**
     * A lane rental is charged on its own card, and only when that card has no active course.
     * Leading zeros do not make it a different card.
     *
     * @return array{allowed: bool, reason: GateTransitReason, sessions_remaining: int, title: ?string, user: ?User, user_name: ?string}|null
     */
    private function consumeLaneRental(?string $cardNumber): ?array
    {
        if (! is_string($cardNumber) || $cardNumber === '') {
            return null;
        }

        $canonical = AccessControlPayload::canonicalCard($cardNumber);
        if ($canonical === '0') {
            return null;
        }

        $rental = LaneRental::query()
            ->with(['lane', 'renter'])
            ->whereRaw("ltrim(access_card_number, '0') = ?", [$canonical])
            ->lockForUpdate()
            ->orderByDesc('id')
            ->first();

        if (! $rental) {
            return null;
        }

        $renter = $rental->renter;
        $name = trim(collect([$renter?->first_name, $renter?->last_name])->filter()->implode(' '));
        $title = $rental->lane?->title;

        if ($rental->sessions_remaining < 1) {
            return [
                'allowed' => false,
                'reason' => GateTransitReason::Exhausted,
                'sessions_remaining' => 0,
                'title' => $title,
                'user' => $renter,
                'user_name' => $name !== '' ? $name : $renter?->mobile,
            ];
        }

        $affected = LaneRental::query()
            ->whereKey($rental->id)
            ->where('sessions_remaining', '>', 0)
            ->update([
                'sessions_remaining' => DB::raw('sessions_remaining - 1'),
                'updated_at' => now(),
            ]);
        $rental->refresh();

        return [
            'allowed' => $affected === 1,
            'reason' => $affected === 1 ? GateTransitReason::Allowed : GateTransitReason::Exhausted,
            'sessions_remaining' => (int) $rental->sessions_remaining,
            'title' => $title,
            'user' => $renter,
            'user_name' => $name !== '' ? $name : $renter?->mobile,
        ];
    }
}
