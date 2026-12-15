<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in([
                UserRole::User->value,
                UserRole::Athlete->value,
                UserRole::LaneRenter->value,
                UserRole::Coach->value,
                UserRole::Admin->value,
                UserRole::Reporter->value,
                UserRole::FinanceManager->value,
            ])],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
            'coach_assignments' => ['nullable', 'array'],
            'coach_assignments.*.course_id' => ['required', 'integer', 'exists:courses,id'],
            'coach_assignments.*.schedule_ids' => ['required', 'array', 'min:1'],
            'coach_assignments.*.schedule_ids.*' => ['integer', 'distinct', 'exists:course_schedules,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User $user */
            $user = $this->route('user');
            $roles = collect($this->input('roles', []))->map(fn ($role) => (string) $role);
            $wantsCoach = $roles->contains(UserRole::Coach->value);

            if ($wantsCoach && ! $user->password && ! filled($this->input('password'))) {
                $validator->errors()->add('password', 'برای نقش مربی باید رمز ورود پنل تعیین شود.');
            }

            if ($wantsCoach && blank($this->input('coach_assignments'))) {
                $validator->errors()->add('coach_assignments', 'حداقل یک دوره و سانس برای مربی انتخاب کنید.');
            }

            if (! $wantsCoach) {
                return;
            }

            foreach ($this->input('coach_assignments', []) as $index => $row) {
                $courseId = (int) ($row['course_id'] ?? 0);
                $scheduleIds = collect($row['schedule_ids'] ?? [])->map(fn ($id) => (int) $id)->all();
                if ($courseId < 1 || ! $scheduleIds) {
                    continue;
                }
                $valid = \App\Models\CourseSchedule::query()
                    ->where('course_id', $courseId)
                    ->whereIn('id', $scheduleIds)
                    ->count();
                if ($valid !== count(array_unique($scheduleIds))) {
                    $validator->errors()->add("coach_assignments.$index.schedule_ids", 'سانس‌ها باید متعلق به همان دوره باشند.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'roles.required' => 'حداقل یک نقش را انتخاب کنید.',
            'roles.min' => 'حداقل یک نقش را انتخاب کنید.',
            'roles.*.in' => 'نقش انتخاب‌شده مجاز نیست.',
            'password.min' => 'رمز عبور حداقل ۸ کاراکتر است.',
            'coach_assignments.*.course_id.required' => 'دوره را انتخاب کنید.',
            'coach_assignments.*.schedule_ids.required' => 'حداقل یک سانس را انتخاب کنید.',
            'coach_assignments.*.schedule_ids.min' => 'حداقل یک سانس را انتخاب کنید.',
        ];
    }
}
