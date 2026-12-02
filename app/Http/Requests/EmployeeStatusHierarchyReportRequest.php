<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class EmployeeStatusHierarchyReportRequest extends FormRequest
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
            'channel_id' => 'nullable|integer|exists:channel_wise_employments,id',
            'designation_id' => 'nullable|integer|exists:designations,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'is_active' => 'nullable|boolean',
            'user_status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'none'])],
            'search' => 'nullable|string|max:150',
        ];
    }

    public function messages(): array
    {
        return [
            'channel_id.exists' => 'The selected channel does not exist.',
            'designation_id.exists' => 'The selected designation does not exist.',
            'branch_id.exists' => 'The selected branch does not exist.',
            'department_id.exists' => 'The selected department does not exist.',
            'user_status.in' => 'User status must be active, inactive, or none.',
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
