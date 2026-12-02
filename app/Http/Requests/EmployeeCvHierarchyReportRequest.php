<?php

namespace App\Http\Requests;

use App\Enums\CandidateStatus;
use App\Models\Candidate;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class EmployeeCvHierarchyReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active') && is_string($this->input('is_active'))) {
            $parsed = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $this->merge(['is_active' => $parsed]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'channel_id' => 'nullable|integer|exists:channel_wise_employments,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'designation_id' => 'nullable|integer|exists:designations,id',
            'candidate_designation_id' => 'nullable|integer|exists:designations,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'search' => 'nullable|string|max:150',
            'is_active' => 'nullable|boolean',
            'source' => ['nullable', 'string', Rule::in([Candidate::SOURCE_DIRECT, Candidate::SOURCE_REFERRAL])],
            'status' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $statuses = array_filter(array_map('trim', explode(',', (string) $value)));
                    $valid = CandidateStatus::values();

                    foreach ($statuses as $status) {
                        if (! in_array($status, $valid, true)) {
                            $fail("The selected status '{$status}' is invalid.");
                            return;
                        }
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'channel_id.exists' => 'The selected channel does not exist.',
            'start_date.date' => 'Start date must be a valid date.',
            'end_date.date' => 'End date must be a valid date.',
            'end_date.after_or_equal' => 'End date must be on or after the start date.',
            'designation_id.exists' => 'The selected designation does not exist.',
            'candidate_designation_id.exists' => 'The selected candidate designation does not exist.',
            'branch_id.exists' => 'The selected branch does not exist.',
            'department_id.exists' => 'The selected department does not exist.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errorMessages = $validator->errors();
        $fieldErrors = collect($errorMessages->getMessages())->map(function ($messages, $field) {
            return ['field' => $field, 'messages' => $messages];
        })->values();

        $message = $fieldErrors->count() > 1
            ? 'There are multiple validation errors. Please review the form and correct the issues.'
            : 'There is an issue with the input for ' . $fieldErrors->first()['field'] . '.';

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => $fieldErrors,
        ], 422));
    }
}
