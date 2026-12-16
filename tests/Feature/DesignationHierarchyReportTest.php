<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDesignationHistory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

function desigHierDepartment(): Department
{
    return Department::firstOrCreate(
        ['code' => 'DHR-DEPT'],
        ['name' => 'Designation Hierarchy Department', 'is_active' => true]
    );
}

function desigHierDesignation(string $name, string $level, string $code, int $requiredCount): Designation
{
    return Designation::firstOrCreate(
        ['code' => $code],
        [
            'department_id' => desigHierDepartment()->id,
            'name' => $name,
            'level' => $level,
            'required_count' => $requiredCount,
            'is_active' => true,
        ]
    );
}

function desigHierEmployee(array $overrides = []): Employee
{
    static $sequence = 0;
    $sequence++;

    return Employee::create(array_merge([
        'f_name' => "DesigHier{$sequence}",
        'l_name' => "Employee{$sequence}",
        'full_name' => "DesigHier{$sequence} Employee{$sequence}",
        'name_with_initials' => "DH{$sequence} E{$sequence}",
        'employee_code' => "DHR-EMP-{$sequence}",
        'designation_id' => desigHierDesignation('Officer', 'entry', 'DHR-OFC', 10)->id,
        'department_id' => desigHierDepartment()->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => "DHR-NIC-{$sequence}",
        'date_of_birth' => '1990-01-01',
        'email' => "desig-hier-{$sequence}@test.local",
        'start_date' => '2025-01-01',
        'is_active' => true,
    ], $overrides));
}

function desigHierFixture(): array
{
    $bmDesignation = desigHierDesignation('Branch Manager', 'Manager', 'DHR-BM', 4);
    $officerDesignation = desigHierDesignation('Officer', 'entry', 'DHR-OFC', 10);
    $tellerDesignation = desigHierDesignation('Teller', 'entry', 'DHR-TLR', 5);

    $bm = desigHierEmployee([
        'designation_id' => $bmDesignation->id,
        'full_name' => 'Beta BM',
        'employee_code' => 'DHR-BM-001',
        'id_number' => 'DHR-NIC-BM-001',
        'email' => 'bm.desig@test.local',
    ]);

    $officerOne = desigHierEmployee([
        'designation_id' => $officerDesignation->id,
        'reporting_manager_id' => $bm->id,
        'full_name' => 'Gamma Officer One',
        'employee_code' => 'DHR-OFC-001',
        'id_number' => 'DHR-NIC-OFC-001',
        'email' => 'officer.one.desig@test.local',
    ]);

    $officerTwo = desigHierEmployee([
        'designation_id' => $officerDesignation->id,
        'reporting_manager_id' => $bm->id,
        'full_name' => 'Delta Officer Two',
        'employee_code' => 'DHR-OFC-002',
        'id_number' => 'DHR-NIC-OFC-002',
        'email' => 'officer.two.desig@test.local',
        'is_active' => false,
    ]);

    // Active linked user for officer one
    $activeUser = User::create([
        'name' => 'Gamma Officer One User',
        'username' => 'dhr_officer_one',
        'email' => 'officer.one.user@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $officerOne->id,
        'is_active' => true,
        'can_login' => true,
    ]);
    $activeUser->forceFill(['created_at' => '2025-01-01 00:00:00'])->save();

    // Linked user that cannot log in (inactive user) for officer two
    $inactiveUser = User::create([
        'name' => 'Delta Officer Two User',
        'username' => 'dhr_officer_two',
        'email' => 'officer.two.user@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $officerTwo->id,
        'is_active' => true,
        'can_login' => false,
    ]);
    $inactiveUser->forceFill(['created_at' => '2025-01-01 00:00:00'])->save();

    return compact('bm', 'officerOne', 'officerTwo', 'bmDesignation', 'officerDesignation', 'tellerDesignation');
}

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => 'PermissionsSeeder']);

    $this->user = User::firstOrCreate(
        ['email' => 'admin@test.com'],
        [
            'name' => 'Super Admin User',
            'username' => 'superadmin_test',
            'password' => bcrypt('password'),
            'user_type' => 'admin',
            'is_active' => true,
            'can_login' => true,
        ]
    );

    $superAdminRole = Role::where('name', 'Super Admin')->where('guard_name', 'api')->first();
    if ($superAdminRole && ! $this->user->hasRole($superAdminRole)) {
        $this->user->assignRole($superAdminRole);
    }

    $this->token = JWTAuth::fromUser($this->user);
});

it('requires authentication', function () {
    $this->getJson('/api/v1/reports/designation-hierarchy')
        ->assertStatus(401);
});

it('forbids users without designation hierarchy report permission', function () {
    $plainUser = User::create([
        'name' => 'No Permission User',
        'username' => 'dhr_noperm',
        'email' => 'noperm.desig@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = JWTAuth::fromUser($plainUser);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/designation-hierarchy')
        ->assertStatus(403);
});

it('allows users granted the Report Designation Hierarchy View permission', function () {
    desigHierFixture();

    $role = Role::create(['name' => 'Desig Hierarchy Viewer', 'guard_name' => 'api']);
    $role->givePermissionTo('Report Designation Hierarchy View');

    $viewer = User::create([
        'name' => 'Desig Hierarchy Viewer',
        'username' => 'dhr_viewer',
        'email' => 'viewer.desig@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);
    $viewer->assignRole($role);

    $token = JWTAuth::fromUser($viewer);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/designation-hierarchy')
        ->assertStatus(200);
});

it('returns the hierarchy rooted at the selected employee with designation counts and percentages', function () {
    $fixture = desigHierFixture();

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?employee_id={$fixture['bm']->id}");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'status',
            'message',
            'data',
            'meta' => [
                'as_of_date',
                'root_employee',
                'total_employees_count',
                'active_users_count',
                'inactive_users_count',
                'designations_summary',
                'monthly_snapshots',
                'matched_count',
                'filters_applied',
            ],
        ]);

    $data = $response->json('data');

    expect($data)->toHaveCount(1);
    expect($data[0]['full_name'])->toBe('Beta BM');
    expect($data[0]['children'])->toHaveCount(2);

    // Total summary under BM: 3 employees (1 active + 2nd inactive), 2 users (1 active + 1 inactive)
    $total = $data[0]['total_summary'];
    expect($total['total_employees'])->toBe(3);
    expect($total['active_employees'])->toBe(2);
    expect($total['inactive_employees'])->toBe(1);
    expect($total['total_users'])->toBe(2);
    expect($total['active_users'])->toBe(1);
    expect($total['inactive_users'])->toBe(1);

    // Designation breakdown under BM: only designations with employees (Teller trimmed)
    $summary = collect($data[0]['designation_summary']);
    expect($summary)->toHaveCount(2);

    $bmRow = $summary->firstWhere('designation.code', 'DHR-BM');
    expect($bmRow['total_count'])->toBe(1);
    expect($bmRow['required_count'])->toBe(4);
    expect($bmRow['percentage'])->toEqual(25.0);

    $officerRow = $summary->firstWhere('designation.code', 'DHR-OFC');
    expect($officerRow['total_count'])->toBe(2);
    expect($officerRow['active_count'])->toBe(1);
    expect($officerRow['inactive_count'])->toBe(1);
    expect($officerRow['required_count'])->toBe(10);
    // Percentage counts active employees only (1 active / 10 required)
    expect($officerRow['percentage'])->toEqual(10.0);

    // Zero-count designation is trimmed from the breakdown
    expect($summary->firstWhere('designation.code', 'DHR-TLR'))->toBeNull();
    expect(collect($response->json('meta.designations_summary'))->firstWhere('designation.code', 'DHR-TLR'))->toBeNull();

    // Lean node: no self_status, no designation.required_count
    expect($data[0])->not->toHaveKey('self_status');
    expect($data[0]['designation'])->not->toHaveKey('required_count');

    // Meta root + totals
    expect($response->json('meta.root_employee.id'))->toBe($fixture['bm']->id);
    expect($response->json('meta.total_employees_count'))->toBe(3);
    expect($response->json('meta.active_users_count'))->toBe(1);
    expect($response->json('meta.inactive_users_count'))->toBe(1);
    expect($response->json('meta.matched_count'))->toBe(3);
});

it('returns monthly snapshots with designation percentages', function () {
    desigHierFixture();

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?months=3');

    $response->assertStatus(200);

    $snapshots = $response->json('meta.monthly_snapshots');

    expect($snapshots)->toHaveCount(3);

    $snapshot = $snapshots[0];
    expect($snapshot)->toHaveKeys(['month', 'as_of_date', 'employees', 'users', 'designations']);
    expect($snapshot['employees']['total'])->toBe(3);
    expect($snapshot['users']['total'])->toBe(2);
    expect($snapshot['users']['active'])->toBe(1);
    expect($snapshot['users']['inactive'])->toBe(1);

    $rows = collect($snapshot['designations']);
    // Only designations with employees (Teller with0 trimmed)
    expect($rows)->toHaveCount(2);
    expect($rows->firstWhere('designation.code', 'DHR-TLR'))->toBeNull();

    $bmRow = $rows->firstWhere('designation.code', 'DHR-BM');
    expect($bmRow['total_count'])->toBe(1);
    expect($bmRow['percentage'])->toEqual(25.0);
});

it('scopes monthly snapshots to the selected employee subtree', function () {
    $fixture = desigHierFixture();

    // A separate top-level employee outside the BM subtree
    desigHierEmployee([
        'full_name' => 'Outside Employee',
        'employee_code' => 'DHR-OUT-001',
        'id_number' => 'DHR-NIC-OUT-001',
        'email' => 'outside.desig@test.local',
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?employee_id={$fixture['bm']->id}&months=2");

    $response->assertStatus(200);

    expect($response->json('meta.total_employees_count'))->toBe(3);
    expect($response->json('meta.monthly_snapshots'))->toHaveCount(2);
    expect($response->json('meta.monthly_snapshots.0.employees.total'))->toBe(3);
});

it('filters joined employees by start date and end date', function () {
    $fixture = desigHierFixture();

    desigHierEmployee([
        'full_name' => 'Late Joiner',
        'employee_code' => 'DHR-LATE-001',
        'id_number' => 'DHR-NIC-LATE-001',
        'email' => 'late.joiner@test.local',
        'start_date' => '2026-03-05',
    ]);

    // Joined-between filter: only the 2026 joiner matches
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?start_date=2026-01-01&end_date=2026-12-31');

    $response->assertStatus(200);
    expect($response->json('meta.matched_count'))->toBe(1);
    expect($response->json('meta.total_employees_count'))->toBe(1);

    // Snapshot range follows start/end: Jan..Dec 2026 capped, months in range only
    $snapshots = $response->json('meta.monthly_snapshots');
    expect(count($snapshots))->toBeGreaterThan(0);
    expect($snapshots[0]['month'])->toBe('2026-01');

    // 2025 joiners excluded
    $response2025 = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?start_date=2025-01-01&end_date=2025-12-31');

    $response2025->assertStatus(200);
    expect($response2025->json('meta.matched_count'))->toBe(3);
    expect($response2025->json('meta.monthly_snapshots.0.month'))->toBe('2025-01');
});

it('uses designation history for as_of_date', function () {
    $fixture = desigHierFixture();

    // Promote BM after 2026-06-30: close appointment row, open Senior Officer row from 2026-07-01
    $bm = $fixture['bm'];
    $bm->update(['designation_id' => $fixture['officerDesignation']->id]);

    EmployeeDesignationHistory::create([
        'employee_id' => $bm->id,
        'designation_id' => $fixture['bmDesignation']->id,
        'department_id' => desigHierDepartment()->id,
        'change_type' => 'appointment',
        'effective_from' => '2025-01-01',
        'effective_to' => '2026-06-30',
        'changed_by' => $this->user->id,
    ]);

    EmployeeDesignationHistory::create([
        'employee_id' => $bm->id,
        'designation_id' => $fixture['officerDesignation']->id,
        'department_id' => desigHierDepartment()->id,
        'change_type' => 'promotion',
        'effective_from' => '2026-07-01',
        'effective_to' => null,
        'changed_by' => $this->user->id,
    ]);

    // As of before the promotion: BM designation shown
    $before = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?employee_id={$bm->id}&as_of_date=2026-06-15");

    $before->assertStatus(200);
    expect($before->json('data.0.designation.id'))->toBe($fixture['bmDesignation']->id);
    expect($before->json('meta.as_of_date'))->toBe('2026-06-15');

    // After the promotion: officer designation shown
    $after = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?employee_id={$bm->id}&as_of_date=2026-08-01");

    $after->assertStatus(200);
    expect($after->json('data.0.designation.id'))->toBe($fixture['officerDesignation']->id);
});

it('returns only matching employees when search filter is active', function () {
    desigHierFixture();

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?search=Gamma Officer One');

    $response->assertStatus(200);

    // BM does not match -> the officer is re-rooted (no non-matching ancestor)
    // and expanded to his (empty) team only
    expect($response->json('meta.matched_count'))->toBe(1);
    expect($response->json('meta.total_employees_count'))->toBe(1);
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.full_name'))->toBe('Gamma Officer One');
    expect($response->json('data.0.children'))->toBe([]);
});

it('expands matched employees to their full team when designation filter is active', function () {
    $fixture = desigHierFixture();

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?designation_id={$fixture['bmDesignation']->id}");

    $response->assertStatus(200);

    // Only BM holds the BM designation, but his whole team is expanded under him
    expect($response->json('meta.matched_count'))->toBe(1);
    expect($response->json('meta.total_employees_count'))->toBe(3);
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.full_name'))->toBe('Beta BM');
    expect($response->json('data.0.children'))->toHaveCount(2);

    // Team headcounts under the matched employee (2 officers:1 active,1 inactive,2 users)
    expect($response->json('data.0.subordinates_summary'))->toMatchArray([
        'total_employees' => 2,
        'active_employees' => 1,
        'inactive_employees' => 1,
        'total_users' => 2,
        'active_users' => 1,
        'inactive_users' => 1,
    ]);
    expect($response->json('data.0.total_summary.total_employees'))->toBe(3);

    // Designation breakdown under BM: BM row + officer row with counts and fill %
    $summary = collect($response->json('data.0.designation_summary'));
    expect($summary)->toHaveCount(2);

    $officerRow = $summary->firstWhere('designation.code', 'DHR-OFC');
    expect($officerRow)->toMatchArray([
        'required_count' => 10,
        'active_count' => 1,
        'inactive_count' => 1,
        'total_count' => 2,
    ]);
    expect($officerRow['percentage'])->toEqual(10.0);

    // Meta designations_summary covers the team, not just the matched employee
    $metaOfficer = collect($response->json('meta.designations_summary'))
        ->firstWhere('designation.code', 'DHR-OFC');
    expect($metaOfficer['total_count'])->toBe(2);
    expect($metaOfficer['active_count'])->toBe(1);
});

it('expands a searched manager to their full team in tree and snapshots', function () {
    desigHierFixture();

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?search=Beta BM');

    $response->assertStatus(200);

    expect($response->json('meta.matched_count'))->toBe(1);
    expect($response->json('meta.total_employees_count'))->toBe(3);
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.full_name'))->toBe('Beta BM');
    expect($response->json('data.0.children'))->toHaveCount(2);
    expect($response->json('data.0.subordinates_summary.total_employees'))->toBe(2);

    // Monthly snapshots count the full team too (employees only, all hired2025-01)
    expect($response->json('meta.monthly_snapshots.0.employees.total'))->toBe(3);
    expect($response->json('meta.monthly_snapshots.0.employees.active'))->toBe(2);
    expect($response->json('meta.monthly_snapshots.0.employees.inactive'))->toBe(1);
});

it('validates the date range order', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?start_date=2026-12-31&end_date=2026-01-01');

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});

it('validates filter references', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-hierarchy?employee_id=999999&months=99');

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});
