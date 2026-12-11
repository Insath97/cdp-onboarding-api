<?php

namespace App\Http\Controllers\V1;

use App\Enums\CandidateStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeCvHierarchyReportRequest;
use App\Http\Requests\EmployeeStatusHierarchyReportRequest;
use App\Models\Candidate;
use App\Models\ChannelHeadHistory;
use App\Models\ChannelWiseEmployment;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDesignationHistory;
use App\Models\User;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Report Channel Wise View', ['channelWiseHierarchyReport']),
            new Middleware('permission:Report View', ['employeeHierarchyReport']),
            new Middleware('permission:Report Employee CV Hierarchy View', ['employeeCvHierarchyReport']),
            new Middleware('permission:Report Employee Status Hierarchy View', ['employeeStatusHierarchyReport']),
            new Middleware('permission:Report Designation View', ['designationChangeReport']),
        ];
    }

    /**
     * GET /api/v1/reports/channel-wise-hierarchy
     *
     * Channel-wise report:
     * - Channel details
     * - Active Channel Head
     * - Under that Head: designation-wise hierarchy with user & employee counts
     */
    public function channelWiseHierarchyReport(Request $request): JsonResponse
    {
        try {
            $channelId = $request->query('channel_id');

            // 1. Retrieve channels
            $channelQuery = ChannelWiseEmployment::query()->where('is_active', true);
            if ($channelId) {
                $channelQuery->where('id', $channelId);
            }
            $channels = $channelQuery->orderBy('name')->get();

            if ($channels->isEmpty()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'No active channels found.',
                    'data' => [],
                ], 200);
            }

            // 2. Retrieve active Channel Heads for these channels
            $currentHeads = ChannelHeadHistory::with([
                'employee.user',
                'employee.designation',
            ])
                ->whereIn('channel_wise_employment_id', $channels->pluck('id'))
                ->current()
                ->get()
                ->keyBy('channel_wise_employment_id');

            // 3. Retrieve all active employees with designations and user accounts for hierarchy tree building
            $allEmployees = Employee::with([
                'user:id,employee_id,username,email,is_active,can_login',
                'designation:id,name,code,level,order_weight',
            ])
                ->where('is_active', true)
                ->select([
                    'id',
                    'full_name',
                    'employee_code',
                    'email',
                    'reporting_manager_id',
                    'designation_id',
                    'is_active',
                ])
                ->get();

            // 4. Build adjacency map (manager_id => subordinates)
            $subordinatesByManager = [];
            foreach ($allEmployees as $emp) {
                if ($emp->reporting_manager_id) {
                    $subordinatesByManager[$emp->reporting_manager_id][] = $emp;
                }
            }

            // 5. Build report per channel
            $report = [];

            foreach ($channels as $channel) {
                /** @var ChannelHeadHistory|null $headRecord */
                $headRecord = $currentHeads->get($channel->id);
                $headEmp = $headRecord?->employee;

                if (! $headEmp) {
                    $report[] = [
                        'channel' => [
                            'id' => $channel->id,
                            'name' => $channel->name,
                            'description' => $channel->description,
                        ],
                        'channel_head' => null,
                        'total_users_count' => 0,
                        'total_employees_count' => 0,
                        'designations_hierarchy' => [],
                    ];

                    continue;
                }

                // Traverse the reporting hierarchy downwards starting from this Channel Head
                $descendants = [];
                $queue = [$headEmp->id];
                $visited = [$headEmp->id => true];

                while (! empty($queue)) {
                    $currentId = array_shift($queue);
                    if (isset($subordinatesByManager[$currentId])) {
                        foreach ($subordinatesByManager[$currentId] as $subordinate) {
                            if (! isset($visited[$subordinate->id])) {
                                $visited[$subordinate->id] = true;
                                $descendants[] = $subordinate;
                                $queue[] = $subordinate->id;
                            }
                        }
                    }
                }

                // Group descendants under this Head by Designation
                $designationGroups = [];

                foreach ($descendants as $descendant) {
                    $desigId = $descendant->designation_id ?? 0;
                    $desig = $descendant->designation;

                    if (! isset($designationGroups[$desigId])) {
                        $designationGroups[$desigId] = [
                            'designation_id' => $desigId ?: null,
                            'designation_name' => $desig?->name ?? 'Unassigned Designation',
                            'designation_code' => $desig?->code ?? 'N/A',
                            'level' => $desig?->level ?? 'entry',
                            'order_weight' => (int) ($desig?->order_weight ?? 0),
                            'users_count' => 0,
                            'employees_count' => 0,
                        ];
                    }

                    $designationGroups[$desigId]['employees_count']++;

                    // Count users who have an active login user account
                    if ($descendant->user && $descendant->user->is_active && $descendant->user->can_login) {
                        $designationGroups[$desigId]['users_count']++;
                    }
                }

                // Sort designations by hierarchy order_weight descending (Director -> Manager -> Executive -> etc.)
                usort($designationGroups, function ($a, $b) {
                    if ($a['order_weight'] !== $b['order_weight']) {
                        return $b['order_weight'] <=> $a['order_weight'];
                    }

                    return strcmp($a['designation_name'], $b['designation_name']);
                });

                $totalEmployees = array_sum(array_column($designationGroups, 'employees_count'));
                $totalUsers = array_sum(array_column($designationGroups, 'users_count'));

                $report[] = [
                    'channel' => [
                        'id' => $channel->id,
                        'name' => $channel->name,
                        'description' => $channel->description,
                    ],
                    'channel_head' => $this->formatChannelHeadData($headRecord, $headEmp),
                    'total_users_count' => $totalUsers,
                    'total_employees_count' => $totalEmployees,
                    'designations_hierarchy' => array_values($designationGroups),
                ];
            }

            $this->logActivity('VIEW_REPORT', 'Report', 'Viewed channel-wise designation hierarchy report');

            return response()->json([
                'status' => 'success',
                'message' => 'Channel-wise designation hierarchy report retrieved successfully.',
                'data' => $report,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('ERROR', 'Report', 'Failed to generate channel-wise hierarchy report: '.$th->getMessage(), null, 'error');

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate channel-wise hierarchy report.',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * GET /api/v1/reports/employee-hierarchy
     *
     * Nested employee hierarchy tree with combined filters:
     * channel_id, branch_id, designation_id, department_id, search, is_active
     */
    public function employeeHierarchyReport(Request $request): JsonResponse
    {
        try {
            $isActive = $request->filled('is_active') ? $request->boolean('is_active') : null;

            $filtersApplied = [
                'channel_id' => $request->filled('channel_id') ? $request->integer('channel_id') : null,
                'branch_id' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
                'designation_id' => $request->filled('designation_id') ? $request->integer('designation_id') : null,
                'department_id' => $request->filled('department_id') ? $request->integer('department_id') : null,
                'search' => $request->filled('search') ? (string) $request->query('search') : null,
                'is_active' => $isActive,
            ];

            // 1. Base hierarchy map (id => manager, manager => children) across all employees
            // so active/inactive filtering never severs an employee from their ancestor chain.
            $baseRows = Employee::query()
                ->select(['id', 'reporting_manager_id'])
                ->get();

            $managerOf = [];
            $childrenOf = [];
            foreach ($baseRows as $row) {
                $managerOf[$row->id] = $row->reporting_manager_id;
                if ($row->reporting_manager_id) {
                    $childrenOf[$row->reporting_manager_id][] = $row->id;
                }
            }

            // 2. Channel scope: employees under the current channel head (BFS down)
            $channelScopeIds = null;
            if ($filtersApplied['channel_id'] !== null) {
                $headRecord = ChannelHeadHistory::query()
                    ->where('channel_wise_employment_id', $filtersApplied['channel_id'])
                    ->current()
                    ->first();

                $headId = $headRecord?->employee_id;

                if (! $headId || ! array_key_exists($headId, $managerOf)) {
                    $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee hierarchy report');

                    return response()->json([
                        'status' => 'success',
                        'message' => 'No active channel head found for the selected channel.',
                        'data' => [],
                        'meta' => [
                            'total_employees_count' => 0,
                            'total_users_count' => 0,
                            'matched_count' => 0,
                            'filters_applied' => $filtersApplied,
                        ],
                    ], 200);
                }

                $channelScopeIds = [$headId => true];
                $queue = [$headId];
                while (! empty($queue)) {
                    $currentId = array_shift($queue);
                    foreach ($childrenOf[$currentId] ?? [] as $childId) {
                        if (! isset($channelScopeIds[$childId])) {
                            $channelScopeIds[$childId] = true;
                            $queue[] = $childId;
                        }
                    }
                }
            }

            // 3. Matched employees (SQL filters, AND-combined)
            $matchedQuery = Employee::query();

            if ($isActive !== null) {
                $matchedQuery->where('is_active', $isActive);
            }

            if ($filtersApplied['branch_id'] !== null) {
                $matchedQuery->where('branch_id', $filtersApplied['branch_id']);
            }
            if ($filtersApplied['designation_id'] !== null) {
                $matchedQuery->where('designation_id', $filtersApplied['designation_id']);
            }
            if ($filtersApplied['department_id'] !== null) {
                $matchedQuery->where('department_id', $filtersApplied['department_id']);
            }
            if ($filtersApplied['search'] !== null) {
                $matchedQuery->search($filtersApplied['search']);
            }
            if ($channelScopeIds !== null) {
                $matchedQuery->whereIn('id', array_keys($channelScopeIds));
            }

            $matchedIds = $matchedQuery->pluck('id')->flip()->all();

            // 4. Keep matched employees plus their ancestors so the tree has no orphans
            $keptIds = [];
            foreach (array_keys($matchedIds) as $employeeId) {
                $keptIds[$employeeId] = true;

                $currentId = $employeeId;
                while (true) {
                    $managerId = $managerOf[$currentId] ?? null;

                    if (! $managerId || ! array_key_exists($managerId, $managerOf) || isset($keptIds[$managerId])) {
                        break;
                    }
                    if ($channelScopeIds !== null && ! isset($channelScopeIds[$managerId])) {
                        break;
                    }

                    $keptIds[$managerId] = true;
                    $currentId = $managerId;
                }
            }

            // 5. Load kept employees with relations and build the tree
            $keptEmployees = Employee::with([
                'user:id,employee_id,username,email,is_active,can_login',
                'designation:id,name,code,level,order_weight',
                'branch:id,name,code',
            ])
                ->whereIn('id', array_keys($keptIds))
                ->get()
                ->keyBy('id');

            $childrenByManager = [];
            foreach ($keptEmployees as $employee) {
                if ($employee->reporting_manager_id && $keptEmployees->has($employee->reporting_manager_id)) {
                    $childrenByManager[$employee->reporting_manager_id][] = $employee;
                }
            }

            $roots = $keptEmployees->filter(
                fn (Employee $employee) => ! $employee->reporting_manager_id
                    || ! $keptEmployees->has($employee->reporting_manager_id)
            )->values()->all();

            $visited = [];
            $tree = $this->buildHierarchyModelTree($roots, $childrenByManager, $visited);
            $report = $this->sortHierarchyNodes($this->formatHierarchyNodes($tree, $matchedIds));
            $summary = $this->summarizeHierarchyNodes($report);

            $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee hierarchy report');

            return response()->json([
                'status' => 'success',
                'message' => 'Employee hierarchy report retrieved successfully.',
                'data' => $report,
                'meta' => [
                    'total_employees_count' => $summary['employees'],
                    'total_users_count' => $summary['users'],
                    'matched_count' => count($matchedIds),
                    'filters_applied' => $filtersApplied,
                ],
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('ERROR', 'Report', 'Failed to generate employee hierarchy report: '.$th->getMessage(), null, 'error');

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate employee hierarchy report.',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * GET /api/v1/reports/employee-cv-hierarchy
     *
     * Channel-wise and employee-hierarchy CV report with status-wise breakdown
     * and advanced filters (channel_id, start_date, end_date, designation_id,
     * candidate_designation_id, branch_id, department_id, status, source, search, is_active).
     */
    public function employeeCvHierarchyReport(EmployeeCvHierarchyReportRequest $request): JsonResponse
    {
        try {
            $isActive = $request->filled('is_active') ? $request->boolean('is_active') : true;

            $filtersApplied = [
                'channel_id' => $request->filled('channel_id') ? $request->integer('channel_id') : null,
                'start_date' => $request->filled('start_date') ? Carbon::parse($request->query('start_date'))->format('Y-m-d') : null,
                'end_date' => $request->filled('end_date') ? Carbon::parse($request->query('end_date'))->format('Y-m-d') : null,
                'designation_id' => $request->filled('designation_id') ? $request->integer('designation_id') : null,
                'candidate_designation_id' => $request->filled('candidate_designation_id') ? $request->integer('candidate_designation_id') : null,
                'branch_id' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
                'department_id' => $request->filled('department_id') ? $request->integer('department_id') : null,
                'status' => $request->filled('status') ? (string) $request->query('status') : null,
                'source' => $request->filled('source') ? (string) $request->query('source') : null,
                'search' => $request->filled('search') ? (string) $request->query('search') : null,
                'is_active' => $isActive,
            ];

            $emptyStatuses = $this->emptyCandidateStatusCounts();
            $statusLabels = $this->candidateStatusLabels();

            // 1. Retrieve active channels (all by default, or specific channel when selected)
            $channelQuery = ChannelWiseEmployment::query()->where('is_active', true);
            if ($filtersApplied['channel_id'] !== null) {
                $channelQuery->where('id', $filtersApplied['channel_id']);
            }
            $channels = $channelQuery->orderBy('name')->get();

            if ($channels->isEmpty()) {
                $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee CV hierarchy report', $filtersApplied);

                return response()->json([
                    'status' => 'success',
                    'message' => 'No active channels found.',
                    'data' => [],
                    'meta' => [
                        'total_channels_count' => 0,
                        'total_employees_count' => 0,
                        'total_users_count' => 0,
                        'matched_count' => 0,
                        'total_cv_count' => 0,
                        'status_counts' => $emptyStatuses,
                        'status_labels' => $statusLabels,
                        'filters_applied' => $filtersApplied,
                    ],
                ], 200);
            }

            // 2. Active Channel Heads for these channels
            $currentHeads = ChannelHeadHistory::with([
                'employee.user',
                'employee.designation',
            ])
                ->whereIn('channel_wise_employment_id', $channels->pluck('id'))
                ->current()
                ->get()
                ->keyBy('channel_wise_employment_id');

            // 3. Base hierarchy adjacency map
            $baseRows = Employee::query()
                ->where('is_active', $isActive)
                ->select(['id', 'reporting_manager_id'])
                ->get();

            $managerOf = [];
            $childrenOf = [];
            foreach ($baseRows as $row) {
                $managerOf[$row->id] = $row->reporting_manager_id;
                if ($row->reporting_manager_id) {
                    $childrenOf[$row->reporting_manager_id][] = $row->id;
                }
            }

            // 4. Global matched employee IDs based on employee filters
            $matchedQuery = Employee::query()->where('is_active', $isActive);
            if ($filtersApplied['branch_id'] !== null) {
                $matchedQuery->where('branch_id', $filtersApplied['branch_id']);
            }
            if ($filtersApplied['designation_id'] !== null) {
                $matchedQuery->where('designation_id', $filtersApplied['designation_id']);
            }
            if ($filtersApplied['department_id'] !== null) {
                $matchedQuery->where('department_id', $filtersApplied['department_id']);
            }
            if ($filtersApplied['search'] !== null) {
                $matchedQuery->search($filtersApplied['search']);
            }
            $globalMatchedIds = $matchedQuery->pluck('id')->flip()->all();

            // 5. Resolve per-channel scope and kept IDs (matched + ancestors inside channel)
            $channelPlans = [];
            $allKeptIds = [];
            foreach ($channels as $channel) {
                /** @var ChannelHeadHistory|null $headRecord */
                $headRecord = $currentHeads->get($channel->id);
                $headEmp = $headRecord?->employee;

                if (! $headEmp || ! array_key_exists($headEmp->id, $managerOf)) {
                    $channelPlans[$channel->id] = [
                        'channel' => $channel,
                        'head_record' => $headRecord,
                        'head_emp' => $headEmp,
                        'kept_ids' => [],
                        'matched_ids' => [],
                    ];
                    continue;
                }

                $plan = $this->collectChannelHierarchyData(
                    $headEmp->id,
                    $managerOf,
                    $childrenOf,
                    $globalMatchedIds
                );

                foreach (array_keys($plan['kept_ids']) as $empId) {
                    $allKeptIds[$empId] = true;
                }

                $channelPlans[$channel->id] = [
                    'channel' => $channel,
                    'head_record' => $headRecord,
                    'head_emp' => $headEmp,
                    'kept_ids' => $plan['kept_ids'],
                    'matched_ids' => $plan['matched_ids'],
                ];
            }

            // 6. Load all kept employees once with relations
            $allKeptEmployees = empty($allKeptIds)
                ? collect()
                : Employee::with([
                    'user:id,employee_id,username,email,is_active,can_login',
                    'designation:id,name,code,level,order_weight',
                    'branch:id,name,code',
                ])
                    ->whereIn('id', array_keys($allKeptIds))
                    ->get()
                    ->keyBy('id');

            // 7. Single grouped SQL query for CV counts per employee & candidate status
            $directCvByEmployee = $this->getDirectCvCountsByEmployee($filtersApplied);

            // 8. Build channel-wise hierarchy trees with CV and status-wise aggregations
            $report = [];
            $globalTotalEmployees = 0;
            $globalTotalUsers = 0;
            $globalMatchedCount = 0;
            $globalTotalCvs = 0;
            $globalStatusCounts = $emptyStatuses;

            foreach ($channelPlans as $plan) {
                /** @var ChannelWiseEmployment $channel */
                $channel = $plan['channel'];
                /** @var ChannelHeadHistory|null $headRecord */
                $headRecord = $plan['head_record'];
                $headEmp = $plan['head_emp'];
                $keptIds = $plan['kept_ids'];
                $channelMatchedIds = $plan['matched_ids'];

                $channelPayload = [
                    'id' => $channel->id,
                    'name' => $channel->name,
                    'description' => $channel->description,
                ];

                $channelHeadPayload = $this->formatChannelHeadData($headRecord, $headEmp);

                if (empty($keptIds)) {
                    $report[] = [
                        'channel' => $channelPayload,
                        'channel_head' => $channelHeadPayload,
                        'summary' => [
                            'total_employees_count' => 0,
                            'total_users_count' => 0,
                            'matched_count' => 0,
                            'total_cv_count' => 0,
                            'status_counts' => $emptyStatuses,
                        ],
                        'hierarchy' => [],
                    ];
                    continue;
                }

                $channelEmployees = $allKeptEmployees
                    ->filter(fn (Employee $employee) => isset($keptIds[$employee->id]))
                    ->keyBy('id');
                $childrenByManager = [];
                foreach ($channelEmployees as $employee) {
                    if ($employee->reporting_manager_id && $channelEmployees->has($employee->reporting_manager_id)) {
                        $childrenByManager[$employee->reporting_manager_id][] = $employee;
                    }
                }

                $roots = $channelEmployees->filter(
                    fn (Employee $employee) => ! $employee->reporting_manager_id
                        || ! $channelEmployees->has($employee->reporting_manager_id)
                )->values()->all();

                $visited = [];
                $tree = $this->buildHierarchyModelTree($roots, $childrenByManager, $visited);
                $hierarchy = $this->sortHierarchyNodes(
                    $this->formatCvHierarchyNodes($tree, $channelMatchedIds, $directCvByEmployee, $emptyStatuses)
                );

                $channelSummary = $this->summarizeCvChannelNodes($hierarchy, $emptyStatuses);
                $channelMatchedCount = count($channelMatchedIds);

                $globalTotalEmployees += $channelSummary['employees'];
                $globalTotalUsers += $channelSummary['users'];
                $globalMatchedCount += $channelMatchedCount;
                $globalTotalCvs += $channelSummary['total_cv_count'];
                $globalStatusCounts = $this->addStatusCounts($globalStatusCounts, $channelSummary['status_counts']);

                $report[] = [
                    'channel' => $channelPayload,
                    'channel_head' => $channelHeadPayload,
                    'summary' => [
                        'total_employees_count' => $channelSummary['employees'],
                        'total_users_count' => $channelSummary['users'],
                        'matched_count' => $channelMatchedCount,
                        'total_cv_count' => $channelSummary['total_cv_count'],
                        'status_counts' => $channelSummary['status_counts'],
                    ],
                    'hierarchy' => $hierarchy,
                ];
            }

            $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee CV hierarchy report', $filtersApplied);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee CV hierarchy report retrieved successfully.',
                'data' => $report,
                'meta' => [
                    'total_channels_count' => count($report),
                    'total_employees_count' => $globalTotalEmployees,
                    'total_users_count' => $globalTotalUsers,
                    'matched_count' => $globalMatchedCount,
                    'total_cv_count' => $globalTotalCvs,
                    'status_counts' => $globalStatusCounts,
                    'status_labels' => $statusLabels,
                    'filters_applied' => $filtersApplied,
                ],
            ], 200);
        } catch (\Throwable $th) {
            $this->logActivity('ERROR', 'Report', 'Failed to generate employee CV hierarchy report: '.$th->getMessage(), null, 'error');

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate employee CV hierarchy report.',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * GET /api/v1/reports/employee-status-hierarchy
     *
     * Channel-wise, designation-wise, and hierarchy-wise report of active/inactive
     * employees and non-admin (staff) user accounts.
     */
    public function employeeStatusHierarchyReport(EmployeeStatusHierarchyReportRequest $request): JsonResponse
    {
        try {
            $filtersApplied = [
                'channel_id' => $request->filled('channel_id') ? $request->integer('channel_id') : null,
                'designation_id' => $request->filled('designation_id') ? $request->integer('designation_id') : null,
                'branch_id' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
                'department_id' => $request->filled('department_id') ? $request->integer('department_id') : null,
                'is_active' => $request->has('is_active') && $request->input('is_active') !== null ? $request->boolean('is_active') : null,
                'user_status' => $request->filled('user_status') ? (string) $request->query('user_status') : null,
                'search' => $request->filled('search') ? (string) $request->query('search') : null,
            ];

            $emptyHeadcounts = $this->emptyHeadcountSummary();

            // 1. Retrieve active channels (all by default, or specific channel when selected)
            $channelQuery = ChannelWiseEmployment::query()->where('is_active', true);
            if ($filtersApplied['channel_id'] !== null) {
                $channelQuery->where('id', $filtersApplied['channel_id']);
            }
            $channels = $channelQuery->orderBy('name')->get();

            if ($channels->isEmpty()) {
                $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee status hierarchy report', $filtersApplied);

                return response()->json([
                    'status' => 'success',
                    'message' => 'No active channels found.',
                    'data' => [],
                    'meta' => array_merge($emptyHeadcounts, [
                        'total_channels_count' => 0,
                        'matched_count' => 0,
                        'filters_applied' => $filtersApplied,
                    ]),
                ], 200);
            }

            // 2. Active Channel Heads for these channels
            $currentHeads = ChannelHeadHistory::with([
                'employee.user',
                'employee.designation',
            ])
                ->whereIn('channel_wise_employment_id', $channels->pluck('id'))
                ->current()
                ->get()
                ->keyBy('channel_wise_employment_id');

            // 3. Base hierarchy adjacency map across all employees (active + inactive)
            $baseRows = Employee::query()
                ->select(['id', 'reporting_manager_id'])
                ->get();

            $managerOf = [];
            $childrenOf = [];
            foreach ($baseRows as $row) {
                $managerOf[$row->id] = $row->reporting_manager_id;
                if ($row->reporting_manager_id) {
                    $childrenOf[$row->reporting_manager_id][] = $row->id;
                }
            }

            // 4. Matched employee IDs (including staff-only user_status filter, excluding admin users)
            $matchedQuery = Employee::query();
            if ($filtersApplied['is_active'] !== null) {
                $matchedQuery->where('is_active', $filtersApplied['is_active']);
            }
            if ($filtersApplied['branch_id'] !== null) {
                $matchedQuery->where('branch_id', $filtersApplied['branch_id']);
            }
            if ($filtersApplied['designation_id'] !== null) {
                $matchedQuery->where('designation_id', $filtersApplied['designation_id']);
            }
            if ($filtersApplied['department_id'] !== null) {
                $matchedQuery->where('department_id', $filtersApplied['department_id']);
            }
            if ($filtersApplied['search'] !== null) {
                $matchedQuery->search($filtersApplied['search']);
            }
            if ($filtersApplied['user_status'] !== null) {
                $this->applyStaffUserStatusFilter($matchedQuery, $filtersApplied['user_status']);
            }
            $globalMatchedIds = $matchedQuery->pluck('id')->flip()->all();

            // Include full descendant subtrees under matched employees when filtering by designation
            $includeMatchedDescendants = $filtersApplied['designation_id'] !== null;

            // 5. Resolve per-channel scope, kept IDs (ancestors + matched + descendants), and counted IDs
            $channelPlans = [];
            $allKeptIds = [];
            foreach ($channels as $channel) {
                /** @var ChannelHeadHistory|null $headRecord */
                $headRecord = $currentHeads->get($channel->id);
                $headEmp = $headRecord?->employee;

                if (! $headEmp || ! array_key_exists($headEmp->id, $managerOf)) {
                    $channelPlans[$channel->id] = [
                        'channel' => $channel,
                        'head_record' => $headRecord,
                        'head_emp' => $headEmp,
                        'kept_ids' => [],
                        'matched_ids' => [],
                        'counted_ids' => [],
                    ];
                    continue;
                }

                $plan = $this->collectStatusHierarchyData(
                    $headEmp->id,
                    $managerOf,
                    $childrenOf,
                    $globalMatchedIds,
                    $includeMatchedDescendants
                );

                foreach (array_keys($plan['kept_ids']) as $empId) {
                    $allKeptIds[$empId] = true;
                }

                $channelPlans[$channel->id] = [
                    'channel' => $channel,
                    'head_record' => $headRecord,
                    'head_emp' => $headEmp,
                    'kept_ids' => $plan['kept_ids'],
                    'matched_ids' => $plan['matched_ids'],
                    'counted_ids' => $plan['counted_ids'],
                ];
            }

            // 6. Load all kept employees once with staff-user + role check, designation, and branch
            $allKeptEmployees = empty($allKeptIds)
                ? collect()
                : Employee::with([
                    'user' => fn ($q) => $q
                        ->select(['id', 'employee_id', 'username', 'email', 'user_type', 'is_active', 'can_login'])
                        ->with('roles:id,name'),
                    'designation:id,name,code,level,order_weight',
                    'branch:id,name,code',
                ])
                    ->whereIn('id', array_keys($allKeptIds))
                    ->get()
                    ->keyBy('id');

            // 7. Build per-channel hierarchy trees, designation summaries, and global meta
            $report = [];
            $globalSummary = $emptyHeadcounts;
            $globalMatchedCount = 0;

            foreach ($channelPlans as $plan) {
                /** @var ChannelWiseEmployment $channel */
                $channel = $plan['channel'];
                /** @var ChannelHeadHistory|null $headRecord */
                $headRecord = $plan['head_record'];
                $headEmp = $plan['head_emp'];
                $keptIds = $plan['kept_ids'];
                $channelMatchedIds = $plan['matched_ids'];
                $countedIds = $plan['counted_ids'];

                $channelPayload = [
                    'id' => $channel->id,
                    'name' => $channel->name,
                    'description' => $channel->description,
                ];
                $channelHeadPayload = $this->formatChannelHeadData($headRecord, $headEmp);

                if (empty($keptIds)) {
                    $report[] = [
                        'channel' => $channelPayload,
                        'channel_head' => $channelHeadPayload,
                        'summary' => array_merge($emptyHeadcounts, ['matched_count' => 0]),
                        'designations_hierarchy' => [],
                        'hierarchy' => [],
                    ];
                    continue;
                }

                $channelEmployees = $allKeptEmployees
                    ->filter(fn (Employee $employee) => isset($keptIds[$employee->id]))
                    ->keyBy('id');

                $childrenByManager = [];
                foreach ($channelEmployees as $employee) {
                    if ($employee->reporting_manager_id && $channelEmployees->has($employee->reporting_manager_id)) {
                        $childrenByManager[$employee->reporting_manager_id][] = $employee;
                    }
                }

                $roots = $channelEmployees->filter(
                    fn (Employee $employee) => ! $employee->reporting_manager_id
                        || ! $channelEmployees->has($employee->reporting_manager_id)
                )->values()->all();

                $visited = [];
                $tree = $this->buildHierarchyModelTree($roots, $childrenByManager, $visited);
                $hierarchy = $this->sortHierarchyNodes(
                    $this->formatStatusHierarchyNodes($tree, $channelMatchedIds)
                );

                // Channel summary & designation-wise breakdown across counted employees
                $countedEmployees = $channelEmployees->filter(
                    fn (Employee $employee) => isset($countedIds[$employee->id])
                );
                $channelSummary = $this->summarizeEmployeesHeadcounts($countedEmployees);
                $designationsHierarchy = $this->buildDesignationStatusBreakdown($countedEmployees);
                $channelMatchedCount = count($channelMatchedIds);

                $globalSummary = $this->addHeadcounts($globalSummary, $channelSummary);
                $globalMatchedCount += $channelMatchedCount;

                $report[] = [
                    'channel' => $channelPayload,
                    'channel_head' => $channelHeadPayload,
                    'summary' => array_merge($channelSummary, ['matched_count' => $channelMatchedCount]),
                    'designations_hierarchy' => $designationsHierarchy,
                    'hierarchy' => $hierarchy,
                ];
            }

            $this->logActivity('VIEW_REPORT', 'Report', 'Viewed employee status hierarchy report', $filtersApplied);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee status hierarchy report retrieved successfully.',
                'data' => $report,
                'meta' => array_merge($globalSummary, [
                    'total_channels_count' => count($report),
                    'matched_count' => $globalMatchedCount,
                    'filters_applied' => $filtersApplied,
                ]),
            ], 200);
        } catch (\Throwable $th) {
            $this->logActivity('ERROR', 'Report', 'Failed to generate employee status hierarchy report: '.$th->getMessage(), null, 'error');

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate employee status hierarchy report.',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function buildHierarchyModelTree(array $employees, array $childrenByManager, array &$visited): array
    {
        $tree = [];

        foreach ($employees as $employee) {
            if (isset($visited[$employee->id])) {
                continue;
            }

            $visited[$employee->id] = true;

            $tree[] = [
                'employee' => $employee,
                'children' => $this->buildHierarchyModelTree(
                    $childrenByManager[$employee->id] ?? [],
                    $childrenByManager,
                    $visited
                ),
            ];
        }

        return $tree;
    }

    private function formatHierarchyNodes(array $tree, array $matchedIds): array
    {
        $nodes = [];

        foreach ($tree as $item) {
            $children = $this->sortHierarchyNodes($this->formatHierarchyNodes($item['children'], $matchedIds));

            $nodes[] = $this->formatHierarchyEmployeeNode(
                $item['employee'],
                $children,
                isset($matchedIds[$item['employee']->id])
            );
        }

        return $nodes;
    }

    private function formatHierarchyEmployeeNode(Employee $employee, array $children, bool $matchesFilter): array
    {
        $subordinatesCount = 0;
        foreach ($children as $child) {
            $subordinatesCount += 1 + $child['total_subordinates_count'];
        }

        return [
            'id' => $employee->id,
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'email' => $employee->email,
            'reporting_manager_id' => $employee->reporting_manager_id,
            'is_active' => (bool) $employee->is_active,
            'matches_filter' => $matchesFilter,
            'designation' => $employee->designation ? [
                'id' => $employee->designation->id,
                'name' => $employee->designation->name,
                'code' => $employee->designation->code,
                'level' => $employee->designation->level,
                'order_weight' => (int) $employee->designation->order_weight,
            ] : null,
            'branch' => $employee->branch ? [
                'id' => $employee->branch->id,
                'name' => $employee->branch->name,
                'code' => $employee->branch->code,
            ] : null,
            'user' => $employee->user ? [
                'id' => $employee->user->id,
                'username' => $employee->user->username,
                'email' => $employee->user->email,
                'is_active' => (bool) $employee->user->is_active,
                'can_login' => (bool) $employee->user->can_login,
            ] : null,
            'total_subordinates_count' => $subordinatesCount,
            'children' => $children,
        ];
    }

    private function sortHierarchyNodes(array $nodes): array
    {
        usort($nodes, function (array $a, array $b) {
            // True top-level roots (no reporting manager) come before orphaned nodes
            $aIsTopRoot = ($a['reporting_manager_id'] ?? null) === null ? 1 : 0;
            $bIsTopRoot = ($b['reporting_manager_id'] ?? null) === null ? 1 : 0;

            if ($aIsTopRoot !== $bIsTopRoot) {
                return $bIsTopRoot <=> $aIsTopRoot;
            }

            $aWeight = $a['designation']['order_weight'] ?? -1;
            $bWeight = $b['designation']['order_weight'] ?? -1;

            if ($aWeight !== $bWeight) {
                return $bWeight <=> $aWeight;
            }

            $aSubordinates = (int) ($a['total_subordinates_count'] ?? 0);
            $bSubordinates = (int) ($b['total_subordinates_count'] ?? 0);

            if ($aSubordinates !== $bSubordinates) {
                return $bSubordinates <=> $aSubordinates;
            }

            return strcmp($a['full_name'], $b['full_name']);
        });

        return $nodes;
    }

    private function summarizeHierarchyNodes(array $nodes): array
    {
        $summary = ['employees' => 0, 'users' => 0];

        foreach ($nodes as $node) {
            $summary['employees']++;
            if ($node['user'] !== null) {
                $summary['users']++;
            }

            $children = $this->summarizeHierarchyNodes($node['children']);
            $summary['employees'] += $children['employees'];
            $summary['users'] += $children['users'];
        }

        return $summary;
    }

    private function collectChannelHierarchyData(
        int $headId,
        array $managerOf,
        array $childrenOf,
        array $globalMatchedIds
    ): array {
        $channelScopeIds = [$headId => true];
        $queue = [$headId];
        while (! empty($queue)) {
            $currentId = array_shift($queue);
            foreach ($childrenOf[$currentId] ?? [] as $childId) {
                if (! isset($channelScopeIds[$childId])) {
                    $channelScopeIds[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        $channelMatchedIds = array_intersect_key($channelScopeIds, $globalMatchedIds);
        $keptIds = [];
        foreach (array_keys($channelMatchedIds) as $employeeId) {
            $keptIds[$employeeId] = true;
            $currentId = $employeeId;
            while (true) {
                $managerId = $managerOf[$currentId] ?? null;
                if (! $managerId || ! array_key_exists($managerId, $managerOf) || isset($keptIds[$managerId]) || ! isset($channelScopeIds[$managerId])) {
                    break;
                }
                $keptIds[$managerId] = true;
                $currentId = $managerId;
            }
        }

        return [
            'kept_ids' => $keptIds,
            'matched_ids' => $channelMatchedIds,
        ];
    }

    private function getDirectCvCountsByEmployee(array $filtersApplied): array
    {
        $query = Candidate::query()
            ->join('users', 'candidates.uploaded_by', '=', 'users.id')
            ->whereNotNull('users.employee_id')
            ->toBase();

        if ($filtersApplied['start_date'] !== null) {
            $query->where('candidates.submitted_at', '>=', Carbon::parse($filtersApplied['start_date'])->startOfDay());
        }

        if ($filtersApplied['end_date'] !== null) {
            $query->where('candidates.submitted_at', '<=', Carbon::parse($filtersApplied['end_date'])->endOfDay());
        }

        if ($filtersApplied['candidate_designation_id'] !== null) {
            $query->where('candidates.designation_id', $filtersApplied['candidate_designation_id']);
        }

        if ($filtersApplied['source'] !== null) {
            $query->where('candidates.source', $filtersApplied['source']);
        }

        if ($filtersApplied['status'] !== null) {
            $statuses = array_filter(array_map('trim', explode(',', $filtersApplied['status'])));
            if (! empty($statuses)) {
                $query->whereIn('candidates.status', $statuses);
            }
        }

        $rows = $query
            ->select('users.employee_id', 'candidates.status', DB::raw('COUNT(candidates.id) as aggregate'))
            ->groupBy('users.employee_id', 'candidates.status')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $empId = (int) $row->employee_id;
            $status = (string) $row->status;
            $counts[$empId][$status] = ($counts[$empId][$status] ?? 0) + (int) $row->aggregate;
        }

        return $counts;
    }

    private function formatCvHierarchyNodes(
        array $tree,
        array $matchedIds,
        array $directCvByEmployee,
        array $emptyStatuses
    ): array {
        $nodes = [];

        foreach ($tree as $item) {
            $children = $this->sortHierarchyNodes(
                $this->formatCvHierarchyNodes($item['children'], $matchedIds, $directCvByEmployee, $emptyStatuses)
            );

            /** @var Employee $employee */
            $employee = $item['employee'];
            $baseNode = $this->formatHierarchyEmployeeNode(
                $employee,
                $children,
                isset($matchedIds[$employee->id])
            );

            $directStatusCounts = $emptyStatuses;
            foreach ($directCvByEmployee[$employee->id] ?? [] as $status => $count) {
                if (array_key_exists($status, $directStatusCounts)) {
                    $directStatusCounts[$status] = $count;
                }
            }
            $directCvCount = array_sum($directStatusCounts);

            $teamStatusCounts = $emptyStatuses;
            foreach ($children as $child) {
                $teamStatusCounts = $this->addStatusCounts($teamStatusCounts, $child['total_status_counts']);
            }
            $teamCvCount = array_sum($teamStatusCounts);

            $totalStatusCounts = $this->addStatusCounts($directStatusCounts, $teamStatusCounts);
            $totalCvCount = $directCvCount + $teamCvCount;

            $baseNode['direct_cv_count'] = $directCvCount;
            $baseNode['direct_status_counts'] = $directStatusCounts;
            $baseNode['team_cv_count'] = $teamCvCount;
            $baseNode['team_status_counts'] = $teamStatusCounts;
            $baseNode['total_cv_count'] = $totalCvCount;
            $baseNode['total_status_counts'] = $totalStatusCounts;

            $nodes[] = $baseNode;
        }

        return $nodes;
    }

    private function summarizeCvChannelNodes(array $nodes, array $emptyStatuses): array
    {
        $summary = [
            'employees' => 0,
            'users' => 0,
            'total_cv_count' => 0,
            'status_counts' => $emptyStatuses,
        ];

        $treeCounts = $this->summarizeHierarchyNodes($nodes);
        $summary['employees'] = $treeCounts['employees'];
        $summary['users'] = $treeCounts['users'];

        foreach ($nodes as $rootNode) {
            $summary['total_cv_count'] += $rootNode['total_cv_count'];
            $summary['status_counts'] = $this->addStatusCounts($summary['status_counts'], $rootNode['total_status_counts']);
        }

        return $summary;
    }

    private function formatChannelHeadData(?ChannelHeadHistory $headRecord, ?Employee $headEmp): ?array
    {
        if (! $headRecord || ! $headEmp) {
            return null;
        }

        return [
            'employee_id' => $headEmp->id,
            'employee_code' => $headEmp->employee_code,
            'full_name' => $headEmp->full_name,
            'email' => $headEmp->email,
            'effective_from' => $headRecord->effective_from ? Carbon::parse($headRecord->effective_from)->format('Y-m-d') : null,
            'designation' => $headEmp->designation ? [
                'id' => $headEmp->designation->id,
                'name' => $headEmp->designation->name,
                'code' => $headEmp->designation->code,
                'level' => $headEmp->designation->level,
                'order_weight' => (int) $headEmp->designation->order_weight,
            ] : null,
        ];
    }

    private function emptyCandidateStatusCounts(): array
    {
        return array_fill_keys(CandidateStatus::values(), 0);
    }

    private function candidateStatusLabels(): array
    {
        $labels = [];
        foreach (CandidateStatus::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }

    private function addStatusCounts(array $base, array $addition): array
    {
        foreach ($addition as $status => $count) {
            $base[$status] = ($base[$status] ?? 0) + (int) $count;
        }

        return $base;
    }

    private function applyStaffUserStatusFilter($query, string $userStatus): void
    {
        $staffScope = function ($uq) {
            $uq->where('user_type', 'staff')
                ->whereDoesntHave('roles', fn ($rq) => $rq->where('name', 'Super Admin'));
        };

        if ($userStatus === 'active') {
            $query->whereHas('user', function ($uq) use ($staffScope) {
                $staffScope($uq);
                $uq->where('is_active', true)->where('can_login', true);
            });
        } elseif ($userStatus === 'inactive') {
            $query->whereHas('user', function ($uq) use ($staffScope) {
                $staffScope($uq);
                $uq->where(function ($sub) {
                    $sub->where('is_active', false)->orWhere('can_login', false);
                });
            });
        } elseif ($userStatus === 'none') {
            $query->whereDoesntHave('user', $staffScope);
        }
    }

    private function collectStatusHierarchyData(
        int $headId,
        array $managerOf,
        array $childrenOf,
        array $globalMatchedIds,
        bool $includeMatchedDescendants
    ): array {
        $channelScopeIds = [$headId => true];
        $queue = [$headId];
        while (! empty($queue)) {
            $currentId = array_shift($queue);
            foreach ($childrenOf[$currentId] ?? [] as $childId) {
                if (! isset($channelScopeIds[$childId])) {
                    $channelScopeIds[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        $channelMatchedIds = array_intersect_key($channelScopeIds, $globalMatchedIds);
        $keptIds = [];
        $countedIds = [];

        foreach (array_keys($channelMatchedIds) as $employeeId) {
            $keptIds[$employeeId] = true;
            $countedIds[$employeeId] = true;

            // Keep ancestors up to the channel head so the hierarchy has no orphans
            $currentId = $employeeId;
            while (true) {
                $managerId = $managerOf[$currentId] ?? null;
                if (! $managerId || ! array_key_exists($managerId, $managerOf) || isset($keptIds[$managerId]) || ! isset($channelScopeIds[$managerId])) {
                    break;
                }
                $keptIds[$managerId] = true;
                $currentId = $managerId;
            }

            // Include subordinates under matched employees (e.g. Branch Manager -> team)
            if ($includeMatchedDescendants) {
                $descQueue = [$employeeId];
                while (! empty($descQueue)) {
                    $parentId = array_shift($descQueue);
                    foreach ($childrenOf[$parentId] ?? [] as $childId) {
                        if (isset($channelScopeIds[$childId]) && ! isset($countedIds[$childId])) {
                            $keptIds[$childId] = true;
                            $countedIds[$childId] = true;
                            $descQueue[] = $childId;
                        }
                    }
                }
            }
        }

        return [
            'kept_ids' => $keptIds,
            'matched_ids' => $channelMatchedIds,
            'counted_ids' => $countedIds,
        ];
    }

    private function formatStatusHierarchyNodes(array $tree, array $matchedIds): array
    {
        $nodes = [];

        foreach ($tree as $item) {
            $formatted = $this->formatStatusHierarchySubtree($item, $matchedIds);
            $nodes[] = $formatted['node'];
        }

        return $nodes;
    }

    private function formatStatusHierarchySubtree(array $item, array $matchedIds): array
    {
        /** @var Employee $employee */
        $employee = $item['employee'];
        $childNodes = [];
        $descendantEmployees = [];

        foreach ($item['children'] as $childItem) {
            $childResult = $this->formatStatusHierarchySubtree($childItem, $matchedIds);
            $childNodes[] = $childResult['node'];
            foreach ($childResult['subtree_employees'] as $descEmp) {
                $descendantEmployees[$descEmp->id] = $descEmp;
            }
        }

        $childNodes = $this->sortHierarchyNodes($childNodes);
        $baseNode = $this->formatHierarchyEmployeeNode(
            $employee,
            $childNodes,
            isset($matchedIds[$employee->id])
        );

        // Exclude admin / Super Admin users from the node's user payload and counts
        $staffUser = $this->resolveNonAdminStaffUser($employee);
        $baseNode['user'] = $staffUser ? [
            'id' => $staffUser->id,
            'username' => $staffUser->username,
            'email' => $staffUser->email,
            'user_type' => $staffUser->user_type,
            'is_active' => (bool) $staffUser->is_active,
            'can_login' => (bool) $staffUser->can_login,
        ] : null;

        $baseNode['self_status'] = [
            'is_active_employee' => (bool) $employee->is_active,
            'user_status' => $this->resolveStaffUserStatus($staffUser),
        ];

        $subordinatesSummary = $this->summarizeEmployeesHeadcounts($descendantEmployees);
        $subtreeEmployees = $descendantEmployees;
        $subtreeEmployees[$employee->id] = $employee;
        $totalSummary = $this->summarizeEmployeesHeadcounts($subtreeEmployees);

        $baseNode['subordinates_summary'] = $subordinatesSummary;
        $baseNode['total_summary'] = $totalSummary;
        $baseNode['subordinates_designations'] = $this->buildDesignationStatusBreakdown($descendantEmployees);

        return [
            'node' => $baseNode,
            'subtree_employees' => $subtreeEmployees,
        ];
    }

    /**
     * GET /api/v1/reports/designation-change
     *
     * Designation change (promotion/transfer/demotion) history report across employees.
     * Each row shows the employee, previous designation -> new designation,
     * effective dates, change type, reason, and who recorded the change.
     */
    public function designationChangeReport(Request $request): JsonResponse
    {
        try {
            $filtersApplied = [
                'employee_id' => $request->filled('employee_id') ? $request->integer('employee_id') : null,
                'designation_id' => $request->filled('designation_id') ? $request->integer('designation_id') : null,
                'department_id' => $request->filled('department_id') ? $request->integer('department_id') : null,
                'change_type' => $request->filled('change_type') ? (string) $request->query('change_type') : null,
                'date_from' => $request->filled('date_from') ? (string) $request->query('date_from') : null,
                'date_to' => $request->filled('date_to') ? (string) $request->query('date_to') : null,
                'is_promotion_only' => $request->has('is_promotion_only') && $request->boolean('is_promotion_only') ? true : null,
                'search' => $request->filled('search') ? (string) $request->query('search') : null,
            ];

            $query = EmployeeDesignationHistory::query()
                ->with([
                    'employee:id,employee_code,full_name,email,designation_id,department_id',
                    'designation:id,name,code,level,order_weight',
                    'department:id,name,code',
                    'changedBy:id,name,email',
                ]);

            if ($filtersApplied['employee_id'] !== null) {
                $query->where('employee_id', $filtersApplied['employee_id']);
            }

            if ($filtersApplied['designation_id'] !== null) {
                $query->where('designation_id', $filtersApplied['designation_id']);
            }

            if ($filtersApplied['department_id'] !== null) {
                $query->where('department_id', $filtersApplied['department_id']);
            }

            if ($filtersApplied['change_type'] !== null) {
                $query->where('change_type', $filtersApplied['change_type']);
            }

            if ($filtersApplied['is_promotion_only'] !== null) {
                $query->where('change_type', 'promotion');
            }

            if ($filtersApplied['date_from'] !== null) {
                $query->where('effective_from', '>=', $filtersApplied['date_from']);
            }

            if ($filtersApplied['date_to'] !== null) {
                $query->where('effective_from', '<=', $filtersApplied['date_to']);
            }

            if ($filtersApplied['search'] !== null) {
                $query->whereHas('employee', function ($q) use ($filtersApplied) {
                    $q->search($filtersApplied['search']);
                });
            }

            // Aggregate counts on a clean clone BEFORE paginate() mutates the builder
            // (paginate adds limit/offset; ORDER BY must be cleared for GROUP BY under only_full_group_by)
            $changeTypeCounts = (clone $query)
                ->reorder()
                ->toBase()
                ->select('change_type', DB::raw('COUNT(*) as aggregate'))
                ->groupBy('change_type')
                ->pluck('aggregate', 'change_type')
                ->map(fn ($count) => (int) $count);

            $perPage = (int) $request->get('per_page', 15);
            $histories = $query->orderBy('effective_from', 'desc')
                ->orderBy('id', 'desc')
                ->paginate($perPage);

            // Build previous-designation lookup per employee for the paginated rows
            $employeeIds = $histories->pluck('employee_id')->unique()->values();
            $previousDesignationMap = [];

            if ($employeeIds->isNotEmpty()) {
                $allHistories = EmployeeDesignationHistory::whereIn('employee_id', $employeeIds)
                    ->orderBy('employee_id')
                    ->orderBy('effective_from')
                    ->orderBy('id')
                    ->get(['id', 'employee_id', 'designation_id']);

                foreach ($allHistories->groupBy('employee_id') as $employeeHistories) {
                    $previousDesignationId = null;

                    foreach ($employeeHistories as $row) {
                        $previousDesignationMap[$row->id] = $previousDesignationId;
                        $previousDesignationId = $row->designation_id;
                    }
                }
            }

            $previousDesignations = Designation::whereIn(
                'id',
                array_filter(array_values($previousDesignationMap))
            )->get(['id', 'name', 'code', 'level', 'order_weight'])->keyBy('id');

            $items = $histories->getCollection()->map(function (EmployeeDesignationHistory $history) use ($previousDesignationMap, $previousDesignations) {
                $previousDesignationId = $previousDesignationMap[$history->id] ?? null;
                $previousDesignation = $previousDesignationId
                    ? $previousDesignations->get($previousDesignationId)
                    : null;

                return [
                    'id' => $history->id,
                    'employee' => $history->employee ? [
                        'id' => $history->employee->id,
                        'employee_code' => $history->employee->employee_code,
                        'full_name' => $history->employee->full_name,
                        'email' => $history->employee->email,
                    ] : null,
                    'change_type' => $history->change_type,
                    'from_designation' => $previousDesignation?->only(['id', 'name', 'code', 'level', 'order_weight']),
                    'to_designation' => $history->designation?->only(['id', 'name', 'code', 'level', 'order_weight']),
                    'department' => $history->department?->only(['id', 'name', 'code']),
                    'effective_from' => $history->effective_from,
                    'effective_to' => $history->effective_to,
                    'is_current' => $history->effective_to === null,
                    'reason' => $history->reason,
                    'changed_by' => $history->changedBy?->only(['id', 'name', 'email']),
                ];
            })->values();

            $this->logActivity('VIEW_REPORT', 'Report', 'Viewed designation change report', $filtersApplied);

            return response()->json([
                'status' => 'success',
                'message' => 'Designation change report retrieved successfully',
                'data' => $items,
                'meta' => [
                    'total_count' => $histories->total(),
                    'matched_count' => $histories->count(),
                    'promotions_count' => (int) ($changeTypeCounts['promotion'] ?? 0),
                    'change_type_counts' => $changeTypeCounts,
                    'current_page' => $histories->currentPage(),
                    'per_page' => $histories->perPage(),
                    'last_page' => $histories->lastPage(),
                    'filters_applied' => $filtersApplied,
                ],
            ], 200);
        } catch (\Throwable $th) {
            $this->logActivity('ERROR', 'Report', 'Failed to generate designation change report: '.$th->getMessage(), null, 'error');

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate designation change report.',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function resolveNonAdminStaffUser(Employee $employee): ?User
    {
        $user = $employee->user;
        if (! $user || $user->user_type !== 'staff') {
            return null;
        }

        if ($user->relationLoaded('roles') && $user->roles->contains('name', 'Super Admin')) {
            return null;
        }

        return $user;
    }

    private function resolveStaffUserStatus(?User $staffUser): string
    {
        if (! $staffUser) {
            return 'none';
        }

        return ($staffUser->is_active && $staffUser->can_login) ? 'active' : 'inactive';
    }

    private function emptyHeadcountSummary(): array
    {
        return [
            'active_employees_count' => 0,
            'inactive_employees_count' => 0,
            'total_employees_count' => 0,
            'active_users_count' => 0,
            'inactive_users_count' => 0,
            'without_user_count' => 0,
            'total_users_count' => 0,
        ];
    }

    private function summarizeEmployeesHeadcounts(iterable $employees): array
    {
        $summary = $this->emptyHeadcountSummary();

        foreach ($employees as $employee) {
            $this->accumulateEmployeeHeadcount($summary, $employee);
        }

        return $summary;
    }

    private function addHeadcounts(array $base, array $addition): array
    {
        foreach ($this->emptyHeadcountSummary() as $key => $_) {
            $base[$key] = ($base[$key] ?? 0) + (int) ($addition[$key] ?? 0);
        }

        return $base;
    }

    private function buildDesignationStatusBreakdown(iterable $employees): array
    {
        $groups = [];

        foreach ($employees as $employee) {
            $desig = $employee->designation;
            $desigId = $employee->designation_id ?? 0;

            if (! isset($groups[$desigId])) {
                $groups[$desigId] = array_merge([
                    'designation_id' => $desigId ?: null,
                    'designation_name' => $desig?->name ?? 'Unassigned Designation',
                    'designation_code' => $desig?->code ?? 'N/A',
                    'level' => $desig?->level ?? 'entry',
                    'order_weight' => (int) ($desig?->order_weight ?? 0),
                ], $this->emptyHeadcountSummary());
            }

            $this->accumulateEmployeeHeadcount($groups[$desigId], $employee);
        }

        $result = array_values($groups);
        usort($result, function (array $a, array $b) {
            if ($a['order_weight'] !== $b['order_weight']) {
                return $b['order_weight'] <=> $a['order_weight'];
            }

            return strcmp($a['designation_name'], $b['designation_name']);
        });

        return $result;
    }

    private function accumulateEmployeeHeadcount(array &$summary, Employee $employee): void
    {
        $summary['total_employees_count']++;
        if ($employee->is_active) {
            $summary['active_employees_count']++;
        } else {
            $summary['inactive_employees_count']++;
        }

        $userStatus = $this->resolveStaffUserStatus($this->resolveNonAdminStaffUser($employee));
        if ($userStatus === 'active') {
            $summary['active_users_count']++;
            $summary['total_users_count']++;
        } elseif ($userStatus === 'inactive') {
            $summary['inactive_users_count']++;
            $summary['total_users_count']++;
        } else {
            $summary['without_user_count']++;
        }
    }
}
