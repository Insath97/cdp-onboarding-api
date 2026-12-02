<?php

use App\Models\Branch;
use App\Models\ChannelHeadHistory;
use App\Models\ChannelWiseEmployment;
use App\Models\Country;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Province;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Models\Zonal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

function statusReportDepartment(): Department
{
    return Department::firstOrCreate(
        ['code' => 'SR-DEPT'],
        ['name' => 'Status Report Department', 'is_active' => true]
    );
}

function statusReportDesignation(string $name, string $level, string $code): Designation
{
    return Designation::firstOrCreate(
        ['code' => $code],
        [
            'department_id' => statusReportDepartment()->id,
            'name' => $name,
            'level' => $level,
            'is_active' => true,
        ]
    );
}

function statusReportEmployee(array $overrides = []): Employee
{
    static $seq = 0;
    $seq++;

    return Employee::create(array_merge([
        'f_name' => "StatusEmp{$seq}",
        'l_name' => "Test{$seq}",
        'full_name' => "StatusEmp{$seq} Test{$seq}",
        'name_with_initials' => "S{$seq} T{$seq}",
        'employee_code' => "SR-EMP-{$seq}",
        'designation_id' => statusReportDesignation('Sales Rep', 'entry', 'SR-REP')->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => "SR-NIC-{$seq}",
        'date_of_birth' => '1990-01-01',
        'email' => "statusemp-{$seq}@test.local",
        'phone_primary' => '0771234567',
        'is_active' => true,
    ], $overrides));
}

function statusReportUser(Employee $employee, string $suffix, array $overrides = []): User
{
    return User::create(array_merge([
        'name' => $employee->full_name,
        'username' => "sr_user_{$suffix}",
        'email' => "sr_user_{$suffix}@test.local",
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ], $overrides));
}

function statusReportBranch(): Branch
{
    $country = Country::firstOrCreate(['code' => 'SR-CTY'], ['name' => 'Status Report Land']);
    $province = Province::firstOrCreate(
        ['code' => 'SR-PRV'],
        ['name' => 'Status Report Province', 'country_id' => $country->id, 'is_active' => true]
    );
    $zonal = Zonal::firstOrCreate(
        ['code' => 'SR-ZNL'],
        ['name' => 'Status Report Zone', 'province_id' => $province->id, 'is_active' => true]
    );
    $region = Region::firstOrCreate(
        ['code' => 'SR-REG'],
        ['name' => 'Status Report Region', 'zonal_id' => $zonal->id, 'is_active' => true]
    );

    return Branch::firstOrCreate(
        ['code' => 'SR-BR1'],
        [
            'name' => 'Status Report Branch',
            'province_id' => $province->id,
            'zone_id' => $zonal->id,
            'region_id' => $region->id,
            'address_line1' => '123 Test Street',
            'city' => 'Colombo',
            'phone_primary' => '0111234567',
            'opening_date' => '2020-01-01',
            'branch_type' => 'main',
            'is_active' => true,
        ]
    );
}

function statusReportFixture(User $adminUser): array
{
    $directorDesig = statusReportDesignation('Director', 'Director', 'SR-DIR');
    $bmDesig = statusReportDesignation('Branch Manager', 'Manager', 'SR-BM');
    $supDesig = statusReportDesignation('Supervisor', 'lead', 'SR-SUP');
    $repDesig = statusReportDesignation('Sales Rep', 'entry', 'SR-REP');
    $branch = statusReportBranch();

    // Channel 1:
    // Head (active emp, admin user -> excluded from user counts)
    //   -> Branch Manager A (active emp, active staff user)
    //        -> Supervisor 1 (active emp, active staff user)
    //        -> Sales Rep 1 (inactive emp, inactive staff user)
    //        -> Sales Rep 2 (active emp, no user)
    //   -> Supervisor 2 (active emp, active staff user, directly under Head)
    $ch1Head = statusReportEmployee([
        'designation_id' => $directorDesig->id,
        'branch_id' => $branch->id,
        'full_name' => 'Channel One Director',
        'employee_code' => 'SR-CH1-DIR',
        'is_active' => true,
    ]);
    // Admin user linked to employee should be excluded from staff user counts
    statusReportUser($ch1Head, 'ch1_head_admin', [
        'user_type' => 'admin',
        'is_active' => true,
        'can_login' => true,
    ]);

    $bmA = statusReportEmployee([
        'designation_id' => $bmDesig->id,
        'reporting_manager_id' => $ch1Head->id,
        'branch_id' => $branch->id,
        'full_name' => 'Alpha Branch Manager',
        'employee_code' => 'SR-CH1-BM1',
        'is_active' => true,
    ]);
    statusReportUser($bmA, 'bm_a', ['is_active' => true, 'can_login' => true]);

    $sup1 = statusReportEmployee([
        'designation_id' => $supDesig->id,
        'reporting_manager_id' => $bmA->id,
        'branch_id' => $branch->id,
        'full_name' => 'Alpha Supervisor',
        'employee_code' => 'SR-CH1-SUP1',
        'is_active' => true,
    ]);
    statusReportUser($sup1, 'sup_1', ['is_active' => true, 'can_login' => true]);

    $rep1 = statusReportEmployee([
        'designation_id' => $repDesig->id,
        'reporting_manager_id' => $bmA->id,
        'branch_id' => $branch->id,
        'full_name' => 'Inactive Sales Rep',
        'employee_code' => 'SR-CH1-REP1',
        'is_active' => false,
    ]);
    statusReportUser($rep1, 'rep_1', ['is_active' => false, 'can_login' => false]);

    $rep2 = statusReportEmployee([
        'designation_id' => $repDesig->id,
        'reporting_manager_id' => $bmA->id,
        'branch_id' => $branch->id,
        'full_name' => 'Active Rep Without User',
        'employee_code' => 'SR-CH1-REP2',
        'is_active' => true,
    ]);

    $sup2 = statusReportEmployee([
        'designation_id' => $supDesig->id,
        'reporting_manager_id' => $ch1Head->id,
        'branch_id' => $branch->id,
        'full_name' => 'Direct Supervisor',
        'employee_code' => 'SR-CH1-SUP2',
        'is_active' => true,
    ]);
    statusReportUser($sup2, 'sup_2', ['is_active' => true, 'can_login' => true]);

    $channel1 = ChannelWiseEmployment::create([
        'name' => 'Channel One',
        'description' => 'Primary channel',
        'is_active' => true,
    ]);
    ChannelHeadHistory::create([
        'channel_wise_employment_id' => $channel1->id,
        'employee_id' => $ch1Head->id,
        'effective_from' => '2026-01-01',
        'changed_by' => $adminUser->id,
    ]);

    // Channel 2:
    // Head (active emp, active staff user) -> Sales Rep 3 (active emp, inactive staff user [can_login=false])
    $ch2Head = statusReportEmployee([
        'designation_id' => $directorDesig->id,
        'branch_id' => $branch->id,
        'full_name' => 'Channel Two Director',
        'employee_code' => 'SR-CH2-DIR',
        'is_active' => true,
    ]);
    statusReportUser($ch2Head, 'ch2_head', ['is_active' => true, 'can_login' => true]);

    $ch2Rep = statusReportEmployee([
        'designation_id' => $repDesig->id,
        'reporting_manager_id' => $ch2Head->id,
        'branch_id' => $branch->id,
        'full_name' => 'Channel Two Rep',
        'employee_code' => 'SR-CH2-REP1',
        'is_active' => true,
    ]);
    statusReportUser($ch2Rep, 'ch2_rep', ['is_active' => true, 'can_login' => false]);

    $channel2 = ChannelWiseEmployment::create([
        'name' => 'Channel Two',
        'description' => 'Secondary channel',
        'is_active' => true,
    ]);
    ChannelHeadHistory::create([
        'channel_wise_employment_id' => $channel2->id,
        'employee_id' => $ch2Head->id,
        'effective_from' => '2026-01-01',
        'changed_by' => $adminUser->id,
    ]);

    return compact('channel1', 'channel2', 'directorDesig', 'bmDesig', 'supDesig', 'repDesig', 'ch1Head', 'bmA');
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
    $this->getJson('/api/v1/reports/employee-status-hierarchy')
        ->assertStatus(401);
});

it('forbids users without employee status hierarchy report permission', function () {
    $plainUser = User::create([
        'name' => 'No Perm User',
        'username' => 'noperm_status_report',
        'email' => 'noperm.statusreport@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = JWTAuth::fromUser($plainUser);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/employee-status-hierarchy')
        ->assertStatus(403);
});

it('allows users with Report Employee Status Hierarchy View permission', function () {
    statusReportFixture($this->user);

    $role = Role::create(['name' => 'Status Report Viewer', 'guard_name' => 'api']);
    $role->givePermissionTo('Report Employee Status Hierarchy View');

    $viewer = User::create([
        'name' => 'Status Report Viewer',
        'username' => 'status_report_viewer',
        'email' => 'viewer.statusreport@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);
    $viewer->assignRole($role);

    $token = JWTAuth::fromUser($viewer);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/employee-status-hierarchy')
        ->assertStatus(200)
        ->assertJsonPath('meta.total_channels_count', 2);
});

it('shows all channels with active and inactive employee and non-admin staff user counts', function () {
    statusReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-status-hierarchy');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'status',
            'message',
            'data' => [
                '*' => [
                    'channel' => ['id', 'name', 'description'],
                    'channel_head',
                    'summary' => [
                        'active_employees_count',
                        'inactive_employees_count',
                        'total_employees_count',
                        'active_users_count',
                        'inactive_users_count',
                        'without_user_count',
                        'total_users_count',
                        'matched_count',
                    ],
                    'designations_hierarchy',
                    'hierarchy',
                ],
            ],
            'meta' => [
                'active_employees_count',
                'inactive_employees_count',
                'total_employees_count',
                'active_users_count',
                'inactive_users_count',
                'without_user_count',
                'total_users_count',
                'total_channels_count',
                'matched_count',
                'filters_applied',
            ],
        ]);

    // Global:
    // Channel 1: 6 employees (5 active, 1 inactive); staff users: 3 active, 1 inactive, 2 without staff user (1 admin excluded + 1 no user)
    // Channel 2: 2 employees (2 active, 0 inactive); staff users: 1 active, 1 inactive
    expect($response->json('meta.total_channels_count'))->toBe(2);
    expect($response->json('meta.total_employees_count'))->toBe(8);
    expect($response->json('meta.active_employees_count'))->toBe(7);
    expect($response->json('meta.inactive_employees_count'))->toBe(1);
    expect($response->json('meta.active_users_count'))->toBe(4);
    expect($response->json('meta.inactive_users_count'))->toBe(2);
    expect($response->json('meta.without_user_count'))->toBe(2);
    expect($response->json('meta.total_users_count'))->toBe(6);

    // Channel 1 head node excludes admin user
    $ch1HeadNode = $response->json('data.0.hierarchy.0');
    expect($ch1HeadNode['full_name'])->toBe('Channel One Director');
    expect($ch1HeadNode['user'])->toBeNull();
    expect($ch1HeadNode['self_status']['user_status'])->toBe('none');
    expect($ch1HeadNode['subordinates_summary']['active_employees_count'])->toBe(4);
    expect($ch1HeadNode['subordinates_summary']['inactive_employees_count'])->toBe(1);
    expect($ch1HeadNode['subordinates_summary']['active_users_count'])->toBe(3);
    expect($ch1HeadNode['subordinates_summary']['inactive_users_count'])->toBe(1);
});

it('returns designation-wise and hierarchy counts for a selected channel', function () {
    $fixture = statusReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-status-hierarchy?channel_id={$fixture['channel1']->id}");

    $response->assertStatus(200);

    expect($response->json('meta.total_channels_count'))->toBe(1);
    expect($response->json('data.0.channel.name'))->toBe('Channel One');

    $designations = collect($response->json('data.0.designations_hierarchy'))->keyBy('designation_code');
    expect($designations['SR-DIR']['total_employees_count'])->toBe(1);
    expect($designations['SR-DIR']['total_users_count'])->toBe(0); // admin excluded
    expect($designations['SR-BM']['active_employees_count'])->toBe(1);
    expect($designations['SR-BM']['active_users_count'])->toBe(1);
    expect($designations['SR-SUP']['active_employees_count'])->toBe(2);
    expect($designations['SR-SUP']['active_users_count'])->toBe(2);
    expect($designations['SR-REP']['active_employees_count'])->toBe(1);
    expect($designations['SR-REP']['inactive_employees_count'])->toBe(1);
    expect($designations['SR-REP']['inactive_users_count'])->toBe(1);
    expect($designations['SR-REP']['without_user_count'])->toBe(1);
});

it('when selecting a designation like branch manager returns matched managers and their subordinate designations and counts', function () {
    $fixture = statusReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-status-hierarchy?channel_id={$fixture['channel1']->id}&designation_id={$fixture['bmDesig']->id}");

    $response->assertStatus(200);

    // Channel summary covers Branch Manager + their 3 subordinates (excluding sibling Direct Supervisor and Director ancestor)
    expect($response->json('data.0.summary.matched_count'))->toBe(1);
    expect($response->json('data.0.summary.total_employees_count'))->toBe(4);
    expect($response->json('data.0.summary.active_employees_count'))->toBe(3);
    expect($response->json('data.0.summary.inactive_employees_count'))->toBe(1);
    expect($response->json('data.0.summary.active_users_count'))->toBe(2);
    expect($response->json('data.0.summary.inactive_users_count'))->toBe(1);
    expect($response->json('data.0.summary.without_user_count'))->toBe(1);

    // Channel designations_hierarchy includes Branch Manager, Supervisor, Sales Rep (no Director, no sibling Supervisor 2)
    $channelDesigs = collect($response->json('data.0.designations_hierarchy'))->keyBy('designation_code');
    expect($channelDesigs->has('SR-DIR'))->toBeFalse();
    expect($channelDesigs['SR-BM']['total_employees_count'])->toBe(1);
    expect($channelDesigs['SR-SUP']['total_employees_count'])->toBe(1);
    expect($channelDesigs['SR-REP']['total_employees_count'])->toBe(2);

    // Hierarchy keeps Director as non-matched ancestor, with Branch Manager and all 3 subordinates underneath
    $headNode = $response->json('data.0.hierarchy.0');
    expect($headNode['full_name'])->toBe('Channel One Director');
    expect($headNode['matches_filter'])->toBeFalse();
    expect($headNode['children'])->toHaveCount(1);

    $bmNode = $headNode['children'][0];
    expect($bmNode['full_name'])->toBe('Alpha Branch Manager');
    expect($bmNode['matches_filter'])->toBeTrue();
    expect($bmNode['children'])->toHaveCount(3);
    expect($bmNode['subordinates_summary']['active_employees_count'])->toBe(2);
    expect($bmNode['subordinates_summary']['inactive_employees_count'])->toBe(1);
    expect($bmNode['subordinates_summary']['active_users_count'])->toBe(1);
    expect($bmNode['subordinates_summary']['inactive_users_count'])->toBe(1);
    expect($bmNode['subordinates_summary']['without_user_count'])->toBe(1);

    $bmSubDesigs = collect($bmNode['subordinates_designations'])->keyBy('designation_code');
    expect($bmSubDesigs['SR-SUP']['active_employees_count'])->toBe(1);
    expect($bmSubDesigs['SR-REP']['active_employees_count'])->toBe(1);
    expect($bmSubDesigs['SR-REP']['inactive_employees_count'])->toBe(1);
});

it('filters by user_status and validates invalid filter values', function () {
    statusReportFixture($this->user);

    $inactiveUsersResponse = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-status-hierarchy?user_status=inactive');

    $inactiveUsersResponse->assertStatus(200);
    expect($inactiveUsersResponse->json('meta.matched_count'))->toBe(2);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-status-hierarchy?user_status=invalid')
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});
