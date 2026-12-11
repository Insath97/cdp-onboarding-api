<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDesignationHistory;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Employee Index', ['index', 'show', 'getDesignationHistory']),
            new Middleware('permission:Employee Create', ['store']),
            new Middleware('permission:Employee Update', ['update']),
            new Middleware('permission:Employee Delete', ['destroy']),
            new Middleware('permission:Employee Toggle Status', ['toggleStatus']),
        ];
    }

    /**
     * Display a listing of employees.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = Employee::with(['designation', 'department', 'branch', 'reportingManager']);

            if ($request->has('search') && $request->search != '') {
                $query->search($request->search);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->filled('department_id')) {
                $query->where('department_id', $request->department_id);
            }

            if ($request->filled('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            if ($request->filled('designation_id')) {
                $query->where('designation_id', $request->designation_id);
            }

            $employees = $query->orderBy('full_name', 'asc')->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'message' => 'Employees retrieved successfully',
                'data' => $employees,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employees',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Store a newly created employee in storage.
     */
    public function store(CreateEmployeeRequest $request)
    {
        try {
            $data = $request->validated();

            if (! empty($data['designation_id']) && ! array_key_exists('department_id', $data)) {
                $designation = Designation::find($data['designation_id']);
                $data['department_id'] = $designation?->department_id;
            }

            $employee = Employee::create($data);

            // Baseline designation history record so promotion history starts on day one
            if ($employee->designation_id) {
                $baselineDate = $employee->start_date ?? $employee->joined_at;

                if ($baselineDate instanceof \Carbon\CarbonInterface) {
                    $baselineDate = $baselineDate->format('Y-m-d');
                }

                EmployeeDesignationHistory::create([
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

            $this->logActivity('CREATE', 'Employee', "Created employee: {$employee->full_name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee created successfully',
                'data' => $employee->load(['designation', 'department', 'branch']),
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Display the specified employee.
     */
    public function show(string $id)
    {
        try {
            $employee = Employee::with([
                'user',
                'reportingManager',
                'province',
                'region',
                'zonal',
                'branch',
                'department',
                'designation',
            ])->find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Employee retrieved successfully',
                'data' => $employee,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Update the specified employee in storage.
     */
    public function update(UpdateEmployeeRequest $request, string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $data = $request->validated();

            $changeType = $data['designation_change_type'] ?? null;
            $changeReason = $data['designation_change_reason'] ?? null;
            $effectiveFrom = $data['designation_effective_from'] ?? now()->format('Y-m-d');
            unset($data['designation_change_type'], $data['designation_change_reason'], $data['designation_effective_from']);

            $oldDesignationId = $employee->designation_id;
            $newDesignationId = array_key_exists('designation_id', $data) ? $data['designation_id'] : $oldDesignationId;
            $designationChanged = $newDesignationId !== null
                && (int) $newDesignationId !== (int) $oldDesignationId;

            $newDesignation = null;
            if ($designationChanged) {
                $newDesignation = Designation::find($newDesignationId);

                if ($newDesignation && ! array_key_exists('department_id', $data)) {
                    $data['department_id'] = $newDesignation->department_id;
                }
            }

            DB::beginTransaction();

            $employee->update($data);

            $historyRecord = null;

            if ($designationChanged) {
                $changeType ??= $this->resolveDesignationChangeType($oldDesignationId, $newDesignationId);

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
                    'department_id' => $employee->department_id,
                    'change_type' => $changeType,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => null,
                    'reason' => $changeReason,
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
            }

            DB::commit();

            $this->logActivity('UPDATE', 'Employee', "Updated employee: {$employee->full_name}", $data);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee updated successfully',
                'data' => $employee->load(['designation', 'department', 'branch']),
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Auto-detect the change type by comparing designation order weights.
     */
    private function resolveDesignationChangeType(?int $oldDesignationId, $newDesignationId): string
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

    /**
     * Get complete designation history timeline (promotions, transfers, etc.) for an employee.
     */
    public function getDesignationHistory(Request $request, string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                $this->logActivity('GET_DESIGNATION_HISTORY_FAILED', 'Employee', "Employee not found with ID: {$id}", ['id' => $id], 'warning');

                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $histories = EmployeeDesignationHistory::where('employee_id', $employee->id)
                ->with([
                    'designation:id,name,code,level,order_weight,department_id',
                    'department:id,name,code',
                    'changedBy:id,name,email',
                ])
                ->orderBy('effective_from', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $designations = Designation::whereIn('id', $histories->pluck('designation_id')->unique())
                ->get(['id', 'name', 'code', 'level', 'order_weight'])
                ->keyBy('id');

            $previousDesignationId = null;
            foreach ($histories as $history) {
                $history->setAttribute(
                    'previous_designation',
                    $previousDesignationId
                        ? $designations->get($previousDesignationId)?->only(['id', 'name', 'code', 'level', 'order_weight'])
                        : null
                );
                $previousDesignationId = $history->designation_id;
            }

            $histories = $histories->reverse()->values();

            $this->logActivity(
                'GET_DESIGNATION_HISTORY',
                'Employee',
                "Retrieved designation history for employee ID: {$id}",
                ['employee_id' => $id]
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Employee designation history retrieved successfully',
                'data' => [
                    'employee' => $employee->only(['id', 'employee_code', 'full_name', 'email', 'designation_id', 'department_id']),
                    'histories' => $histories,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve designation history',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Remove the specified employee from storage.
     */
    public function destroy(string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            if (!auth('api')->user()->hasRole('Super Admin')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only Super Admin can delete employees'
                ], 403);
            }

            $employeeName = $employee->full_name;
            $employee->delete();

            $this->logActivity('DELETE', 'Employee', "Deleted employee: {$employeeName}");

            return response()->json([
                'status' => 'success',
                'message' => 'Employee deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete employee',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get a list of active employees (lightweight list with optional filters).
     */
    public function getActiveList(Request $request)
    {
        try {
            $query = Employee::active();

            if ($request->filled('search')) {
                $query->search($request->search);
            }

            if ($request->filled('department_id')) {
                $query->where('department_id', $request->department_id);
            }

            if ($request->filled('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            if ($request->filled('designation_id')) {
                $query->where('designation_id', $request->designation_id);
            }

            if ($request->filled('region_id')) {
                $query->where('region_id', $request->region_id);
            }

            if ($request->filled('zonal_id')) {
                $query->where('zonal_id', $request->zonal_id);
            }

            if ($request->filled('province_id')) {
                $query->where('province_id', $request->province_id);
            }

            if ($request->filled('employee_type')) {
                $query->where('employee_type', $request->employee_type);
            }

            if ($request->filled('reporting_manager_id')) {
                $query->where('reporting_manager_id', $request->reporting_manager_id);
            }

            $employees = $query->orderBy('full_name', 'asc')->get([
                'id', 'f_name', 'l_name', 'full_name', 'employee_code',
                'designation_id', 'department_id', 'branch_id', 'is_active',
            ]);

            if ($employees->isEmpty()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'No active employees found',
                    'data' => [],
                ], 200);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Active employees retrieved successfully',
                'data' => $employees,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve active employees',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Toggle the active status of the specified employee.
     */
    public function toggleStatus(string $id)
    {
        try {
            $employee = Employee::find($id);

            if (! $employee) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Employee not found',
                ], 404);
            }

            $employee->is_active = !$employee->is_active;
            $employee->save();

            $this->logActivity('TOGGLE_STATUS', 'Employee', "Toggled employee status: {$employee->full_name} (" . ($employee->is_active ? 'Active' : 'Inactive') . ")");

            return response()->json([
                'status' => 'success',
                'message' => 'Employee status updated successfully',
                'data' => [
                    'id' => $employee->id,
                    'is_active' => $employee->is_active,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle employee status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
