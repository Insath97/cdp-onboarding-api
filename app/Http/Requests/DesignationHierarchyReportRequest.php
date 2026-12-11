<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class DesignationHierarchyReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active') && is_string($this->input('is_active'))) {
            $raw = strtolower(trim($this->input('is_active')));
            if ($raw === 'all' || $raw === '') {
                $this->merge(['is_active' => null]);

                return;
            }

            $parsed = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $this->merge(['is_active' => $parsed]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'employee_id' => 'nullable|integer|exists:employees,id',
            'channel_id' => 'nullable|integer|exists:channel_wise_employments,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'designation_id' => 'nullable|integer|exists:designations,id',
            'employee_type' => ['nullable', 'string', Rule::in(['permanent', 'contract', 'internship', 'probation'])],
            'is_active' => 'nullable|boolean',
            'search' => 'nullable|string|max:150',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'as_of_date' => 'nullable|date',
            'months' => 'nullable|integer|min:1|max:24',
            // Snapshot creation only (ignored by the GET report)
            'title' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.exists' => 'The selected employee does not exist.',
            'channel_id.exists' => 'The selected channel does not exist.',
            'branch_id.exists' => 'The selected branch does not exist.',
            'department_id.exists' => 'The selected department does not exist.',
            'designation_id.exists' => 'The selected designation does not exist.',
            'employee_type.in' => 'Employee type must be permanent, contract, internship, or probation.',
            'end_date.after_or_equal' => 'End date must be on or after start date.',
            'months.min' => 'Months must be at least 1.',
            'months.max' => 'Months cannot exceed 24.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errorMessages = $validator->errors();

        $fieldErrors = collect($errorMessages->getMessages())->map(function ($messages, $field) {
            return [
                'field' => $field,
                'messages' => $messages,
            ];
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
