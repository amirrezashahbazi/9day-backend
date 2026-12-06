<?php

namespace App\Http\Requests\Admin;

use App\Enums\EducationLevel;
use App\Enums\Gender;
use App\Enums\ReferralSource;
use App\Http\Requests\Concerns\RejectsPersianDigits;
use App\Models\User;
use App\Rules\IranianNationalCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserProfileRequest extends FormRequest
{
    use RejectsPersianDigits {
        withValidator as rejectPersianDigitsValidator;
    }

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $input = $this->all();

        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $input[$key] = trim($value);
            }
        }

        foreach ([
            'landline',
            'emergency_phone_1',
            'emergency_phone_2',
            'district_id',
            'referral_other',
            'illness_skin_description',
            'illness_respiratory_description',
            'illness_cardiac_description',
            'illness_other_description',
            'medication',
            'previous_coach',
            'history_duration',
            'previous_club',
            'address',
        ] as $field) {
            if (array_key_exists($field, $input) && $input[$field] === '') {
                $input[$field] = null;
            }
        }

        $this->replace($input);
    }

    public function withValidator(Validator $validator): void
    {
        $this->rejectPersianDigitsValidator($validator);

        $validator->after(function (Validator $validator): void {
            $subject = $this->subject();
            if (! $subject) {
                return;
            }

            if ($this->exists('emergency_phone_1') || $this->exists('emergency_phone_2')) {
                $first = (string) ($this->input('emergency_phone_1') ?? $subject->emergency_phone_1 ?? '');
                $second = (string) ($this->input('emergency_phone_2') ?? $subject->emergency_phone_2 ?? '');
                if ($first !== '' && $first === $second) {
                    $validator->errors()->add('emergency_phone_2', 'شماره‌های ضروری نباید یکسان باشند.');
                }
            }
        });
    }

    private function subject(): ?User
    {
        $user = $this->route('user');

        return $user instanceof User ? $user : null;
    }

    public function rules(): array
    {
        $userId = $this->subject()?->id;
        $name = ['sometimes', 'required', 'string', 'min:2', 'max:100', 'regex:/^[\p{Arabic}A-Za-z\s\x{200C}]+$/u'];
        $optionalName = ['sometimes', 'nullable', 'string', 'min:2', 'max:100', 'regex:/^[\p{Arabic}A-Za-z\s\x{200C}]+$/u'];
        $optionalText = ['sometimes', 'nullable', 'string', 'min:2', 'max:150', 'regex:/^[\p{Arabic}A-Za-z0-9\s\x{200C}\-]+$/u'];

        return [
            'first_name' => $name,
            'last_name' => $name,
            'father_name' => $name,
            'issued_from' => $name,
            'national_code' => [
                'sometimes',
                'required',
                'string',
                new IranianNationalCode,
                Rule::unique('users', 'national_code')->ignore($userId)->whereNull('deleted_at'),
            ],
            'birth_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after:1920-01-01', 'before:today'],
            'gender' => ['sometimes', 'required', Rule::enum(Gender::class)],
            'education_level' => ['sometimes', 'required', Rule::enum(EducationLevel::class)],
            'mobile' => [
                'sometimes',
                'required',
                'regex:/^09[0-9]{9}$/',
                Rule::unique('users', 'mobile')->ignore($userId)->whereNull('deleted_at'),
            ],
            'landline' => ['sometimes', 'nullable', 'regex:/^0[1-8][0-9]{9}$/'],
            'emergency_phone_1' => ['sometimes', 'required', 'regex:/^09[0-9]{9}$/'],
            'emergency_phone_2' => ['sometimes', 'required', 'regex:/^09[0-9]{9}$/', 'different:emergency_phone_1'],
            'address' => ['sometimes', 'required', 'string', 'min:5', 'max:255', 'regex:/^[\p{Arabic}A-Za-z0-9\s\x{200C}\-،,.\/]+$/u'],
            'province_id' => ['sometimes', 'required', 'integer', Rule::exists('provinces', 'id')->whereNull('deleted_at')],
            'city_id' => ['sometimes', 'required', 'integer', Rule::exists('cities', 'id')->whereNull('deleted_at')],
            'district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('districts', 'id')->whereNull('deleted_at')],
            'referral_source' => ['sometimes', 'required', Rule::enum(ReferralSource::class)],
            'referral_other' => ['sometimes', 'nullable', 'string', 'min:2', 'max:255'],
            'has_illness' => ['sometimes', 'required', 'boolean'],
            'illness_skin' => ['sometimes', 'boolean'],
            'illness_skin_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'illness_respiratory' => ['sometimes', 'boolean'],
            'illness_respiratory_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'illness_cardiac' => ['sometimes', 'boolean'],
            'illness_cardiac_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'illness_other' => ['sometimes', 'boolean'],
            'illness_other_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'takes_medication' => ['sometimes', 'required', 'boolean'],
            'medication' => ['sometimes', 'nullable', 'string', 'max:255'],
            'has_sport_history' => ['sometimes', 'required', 'boolean'],
            'previous_coach' => $optionalName,
            'history_duration' => $optionalText,
            'previous_club' => $optionalText,
        ];
    }

    public function messages(): array
    {
        return [
            'first_name.required' => 'نام را وارد کنید.',
            'last_name.required' => 'نام خانوادگی را وارد کنید.',
            'father_name.required' => 'نام پدر را وارد کنید.',
            'issued_from.required' => 'محل صدور را وارد کنید.',
            'national_code.required' => 'کد ملی را وارد کنید.',
            'national_code.unique' => 'این کد ملی قبلاً ثبت شده است.',
            'birth_date.required' => 'تاریخ تولد را وارد کنید.',
            'gender.required' => 'جنسیت را انتخاب کنید.',
            'education_level.required' => 'مقطع را انتخاب کنید.',
            'mobile.required' => 'موبایل را وارد کنید.',
            'mobile.regex' => 'موبایل باید ۱۱ رقم و با ۰۹ شروع شود.',
            'mobile.unique' => 'این موبایل قبلاً ثبت شده است.',
            'landline.regex' => 'تلفن ثابت معتبر نیست.',
            'emergency_phone_1.required' => 'شماره ضروری اول را وارد کنید.',
            'emergency_phone_2.required' => 'شماره ضروری دوم را وارد کنید.',
            'emergency_phone_2.different' => 'شماره‌های ضروری نباید یکسان باشند.',
            'address.required' => 'نشانی را وارد کنید.',
            'province_id.required' => 'استان را انتخاب کنید.',
            'city_id.required' => 'شهر را انتخاب کنید.',
        ];
    }
}
