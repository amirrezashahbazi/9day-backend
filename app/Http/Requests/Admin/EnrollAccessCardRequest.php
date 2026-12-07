<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EnrollAccessCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('card_number')) {
            $this->merge([
                'card_number' => preg_replace('/\D+/', '', (string) $this->input('card_number')),
            ]);
        }

        if ($this->filled('kind')) {
            $this->merge([
                'kind' => trim((string) $this->input('kind')),
            ]);
        }
    }

    public function rules(): array
    {
        $kind = (string) $this->input('kind', 'profile');

        return [
            'card_number' => ['required', 'string', 'min:4', 'max:20'],
            'kind' => ['nullable', 'string', Rule::in(['profile', 'course_enrollment', 'lane_rental', 'time_slot'])],
            'target_id' => [
                Rule::requiredIf(in_array($kind, ['course_enrollment', 'lane_rental', 'time_slot'], true)),
                'nullable',
                'integer',
                'min:1',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'card_number.required' => 'شماره کارت را وارد کنید.',
            'card_number.min' => 'شماره کارت معتبر نیست.',
            'card_number.max' => 'شماره کارت معتبر نیست.',
            'kind.in' => 'نوع کارت معتبر نیست.',
            'target_id.required' => 'مورد مربوط به کارت مشخص نیست.',
        ];
    }
}
