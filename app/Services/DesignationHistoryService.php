<?php

namespace App\Services;

use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDesignationHistory;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;

class DesignationHistoryService
{
    use ActivityLogTrait;

    /**
     * Record the baseline (appointment) designation history row for a newly created employee.
     */
    public function recordBaseline(Employee $employee, ?string $effectiveFrom = null): ?EmployeeDesignationHistory
    {
        if (! $employee->designation_id) {
            return null;
        }

        if ($employee->department_id === null) {
            $departmentId = Designation::find($employee->designation_id)?->department_id;

            if ($departmentId !== null) {
                $employee->department_id = $departmentId;
                $employee->save();
            }
        }

        $baselineDate = $effectiveFrom ?? $employee->start_date ?? $employee->joined_at;

        if ($baselineDate instanceof \Carbon\CarbonInterface) {
            $baselineDate = $baselineDate->format('Y-m-d');
        }

        return EmployeeDesignationHistory::create([
            'employee_id' => $employee->id,
            'designation_id' => $employee->designation_id,
            'department_id' => $employee->department_id,
            'change_type' => 'appointment',
            'effective_from' => $baselineDate ?? now()->format('Y-m-d'),
            'effective_to' => null,
            'reason' => 'Employee appointment',
            'changed_by' => auth()->id(),
        ]);
    }

    /**
     * Close the currently active history row and open a new one when the designation changes.
     */
    public function handleDesignationChange(
        Employee $employee,
        ?int $oldDesignationId,
        int|null|string $newDesignationId,
        ?string $changeType = null,
        ?string $reason = null,
        ?string $effectiveFrom = null,
        ?int $departmentId = null
    ): ?EmployeeDesignationHistory {
        if ($newDesignationId === null || (int) $newDesignationId === (int) $oldDesignationId) {
            return null;
        }

        $effectiveFrom ??= now()->format('Y-m-d');
        $changeType ??= $this->resolveDesignationChangeType($oldDesignationId, $newDesignationId);

        if ($departmentId === null) {
            $departmentId = Designation::find($newDesignationId)?->department_id;

            if ($departmentId !== null && (int) $employee->department_id !== (int) $departmentId) {
                $employee->department_id = $departmentId;
                $employee->save();
            }
        }

        $activeHistory = EmployeeDesignationHistory::where('employee_id', $employee->id)
            ->current()
            ->first();

        if ($activeHistory) {
            $closeDate = Carbon::parse($effectiveFrom)->subDay()->format('Y-m-d');
            $prevEffectiveFrom = Carbon::parse($activeHistory->effective_from)->format('Y-m-d');

            if ($closeDate < $prevEffectiveFrom) {
                $closeDate = $prevEffectiveFrom;
            }

            $activeHistory->effective_to = $closeDate;
            $activeHistory->save();
        }

        $historyRecord = EmployeeDesignationHistory::create([
            'employee_id' => $employee->id,
            'designation_id' => $newDesignationId,
            'department_id' => $departmentId ?? $employee->department_id,
            'change_type' => $changeType,
            'effective_from' => $effectiveFrom,
            'effective_to' => null,
            'reason' => $reason,
            'changed_by' => auth()->id(),
        ]);

        $this->logActivity(
            'DESIGNATION_CHANGE',
            'Employee',
            "Designation changed for employee: {$employee->full_name}",
            [
                'employee_id' => $employee->id,
                'old_designation_id' => $oldDesignationId,
                'new_designation_id' => $newDesignationId,
                'change_type' => $changeType,
                'effective_from' => $effectiveFrom,
                'history_record_id' => $historyRecord->id,
            ]
        );

        return $historyRecord;
    }

    /**
     * Auto-detect the change type by comparing designation order weights.
     */
    public function resolveDesignationChangeType(?int $oldDesignationId, int|null|string $newDesignationId): string
    {
        $oldDesignation = $oldDesignationId ? Designation::find($oldDesignationId) : null;
        $newDesignation = Designation::find($newDesignationId);

        if (! $oldDesignation || ! $newDesignation) {
            return 'transfer';
        }

        if ($newDesignation->order_weight > $oldDesignation->order_weight) {
            return 'promotion';
        }

        if ($newDesignation->order_weight < $oldDesignation->order_weight) {
            return 'demotion';
        }

        return 'transfer';
    }
}
