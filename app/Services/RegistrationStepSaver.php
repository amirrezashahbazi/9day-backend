<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\City;
use App\Models\Course;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RegistrationStepSaver
{
    public ?Invoice $lastIssuedInvoice = null;

    public function __construct(
        private CourseEnrollmentService $enrollments,
        private CourseEnrollmentBilling $billing,
        private FederationMembershipClient $federation,
    ) {
    }

    public function save(User $user, int $step, Request $request): User
    {
        $data = $request->safe()->except([
            'signature_confirmed',
            'terms_accepted',
            'course_id',
            'sessions_total',
            'schedule_ids',
            'federation_inquiry',
            'has_first_degree_relative',
            'relative_mobile',
            'relative_relation',
        ]);

        if ($step === 2) {
            $city = City::query()->find($data['city_id'] ?? null);
            $flag = $city?->getAttributes()['has_districts'] ?? null;
            $hasDistricts = in_array($flag, [true, 1, '1', 't', 'true'], true);
            if (! $hasDistricts) {
                $data['district_id'] = null;
            }
        }

        if ($step === 4 && ($data['referral_source'] ?? null) !== 'other') {
            $data['referral_other'] = null;
        }

        if ($step === 5) {
            foreach (['skin', 'respiratory', 'cardiac', 'other'] as $type) {
                $selected = $request->boolean('has_illness') && $request->boolean('illness_'.$type);
                $data['illness_'.$type] = $selected;
                if (! $selected) {
                    $data['illness_'.$type.'_description'] = null;
                }
            }

            if (! $request->boolean('takes_medication')) {
                $data['medication'] = null;
            }
        }

        if ($step === 6 && ! $request->boolean('has_sport_history')) {
            $data['previous_coach'] = null;
            $data['history_duration'] = null;
            $data['previous_club'] = null;
        }

        if ($step === 3) {
            foreach (['course_swimming', 'course_water_polo', 'course_diving', 'course_private', 'course_semi_private'] as $flag) {
                $data[$flag] = (bool) ($data[$flag] ?? false);
            }
        }

        if ($step === 1 && $request->boolean('federation_inquiry')) {
            $snapshot = $this->federation->cached((string) $request->input('national_code'));
            $user->federation_inquiry = true;
            $user->federation_inquired_at = now();
            if ($snapshot) {
                $user->federation_snapshot = $snapshot;
            }
        }

        $user->fill($data);

        if ($user->registration_step < $step) {
            $user->registration_step = $step;
        }

        if ($step === 7) {
            $user->signed_at = now();
            $user->registration_completed_at = now();

            $byAdmin = $request->user()
                && $request->user()->id !== $user->id
                && $request->user()->isStaff();

            if ($byAdmin) {
                $user->status = UserStatus::Active;
                $user->access_granted_at ??= now();
            } elseif ($user->status === UserStatus::Draft) {
                $user->status = UserStatus::Pending;
            }
        }

        $user->save();

        if ($step === 2) {
            $this->syncKinship($user, $request);
        }

        $this->lastIssuedInvoice = null;

        if ($step === 3 && $request->boolean('skip_course')) {
            // Admin may skip course enrollment (lane/session-only users).
        } elseif ($step === 3 && $request->filled('course_id')) {
            $course = Course::query()->findOrFail((int) $request->input('course_id'));
            $sessions = $request->filled('sessions_total') ? (int) $request->input('sessions_total') : null;
            $scheduleIds = collect($request->input('schedule_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->values()
                ->all();
            $actor = $request->user();
            $staffActor = $actor && $actor->id !== $user->id && $actor->isStaff() ? $actor : null;
            try {
                $enrollment = $this->enrollments->enroll(
                    $user,
                    $course,
                    $sessions,
                    $staffActor,
                    null,
                    $scheduleIds,
                );
                // Admin/staff registration must create the unpaid invoice immediately.
                if ($staffActor) {
                    $this->lastIssuedInvoice = $this->billing->issueForEnrollment(
                        $user,
                        $course,
                        $enrollment,
                        false,
                        $staffActor,
                    );
                }
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'schedule_ids' => [$exception->getMessage()],
                ]);
            }
        }

        $user->load(['province', 'city', 'district', 'introducer', 'kinships.relative']);

        Log::channel('registration')->info('Registration step saved', [
            'user_id' => $user->id,
            'step' => $step,
            'completed' => $user->registration_completed_at !== null,
            'by_admin' => $request->user()?->id !== $user->id,
            'actor_id' => $request->user()?->id,
        ]);

        return $user;
    }

    private function syncKinship(User $user, Request $request): void
    {
        if (! $request->boolean('has_first_degree_relative')) {
            $user->kinships()->delete();

            return;
        }

        $relative = User::query()
            ->where('mobile', $request->string('relative_mobile')->toString())
            ->firstOrFail();

        $user->kinships()->where('relative_user_id', '!=', $relative->id)->delete();
        $user->kinships()->updateOrCreate(
            ['relative_user_id' => $relative->id],
            ['relation' => $request->string('relative_relation')->toString()],
        );
        $user->load('kinships.relative');
    }
}
