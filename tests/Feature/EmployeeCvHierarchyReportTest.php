<?php

use App\Enums\CandidateStatus;
use App\Models\Branch;
use App\Models\Candidate;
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

function cvReportDepartment(): Department
{
    return Department::firstOrCreate(
        ['code' => 'CVR-DEPT'],
        ['name' => 'CV Report Department', 'is_active' => true]
    );
}

function cvReportDesignation(string $name, string $level, string $code): Designation
{
    return Designation::firstOrCreate(
        ['code' => $code],
        [
            'department_id' => cvReportDepartment()->id,
            'name' => $name,
            'level' => $level,
            'is_active' => true,
        ]
    );
}

function cvReportEmployee(array $overrides = []): Employee
{
    static $sequence = 0;
    $sequence++;

    return Employee::create(array_merge([
        'f_name' => "CvEmp{$sequence}",
        'l_name' => "Test{$sequence}",
        'full_name' => "CvEmp{$sequence} Test{$sequence}",
        'name_with_initials' => "C{$sequence} T{$sequence}",
        'employee_code' => "CVR-EMP-{$sequence}",
        'designation_id' => cvReportDesignation('Officer', 'entry', 'CVR-OFF')->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => "CVR-NIC-{$sequence}",
        'date_of_birth' => '1990-01-01',
        'email' => "cvemp-{$sequence}@test.local",
        'phone_primary' => '0771234567',
        'is_active' => true,
    ], $overrides));
}

function cvReportUserForEmployee(Employee $employee, string $suffix): User
{
    return User::create([
        'name' => $employee->full_name,
        'username' => "cvr_user_{$suffix}",
        'email' => "cvr_user_{$suffix}@test.local",
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);
}

function cvReportCandidate(User $uploader, Designation $designation, CandidateStatus $status, string $submittedAt, ?Employee $channelHead = null): Candidate
{
    static $candidateSeq = 0;
    $candidateSeq++;

    return Candidate::create([
        'first_name' => "Candidate{$candidateSeq}",
        'last_name' => 'Applicant',
        'nic_number' => sprintf('90123%04dV', $candidateSeq),
        'phone_number' => sprintf('077000%04d', $candidateSeq),
        'designation_id' => $designation->id,
        'expected_salary' => 50000,
        'cv_path' => "candidates/cv_{$candidateSeq}.pdf",
        'status' => $status->value,
        'source' => Candidate::SOURCE_REFERRAL,
        'uploaded_by' => $uploader->id,
        'submitted_at' => $submittedAt,
        'channel_head_employee_id' => $channelHead?->id,
    ]);
}

function cvReportBranch(): Branch
{
    $country = Country::firstOrCreate(['code' => 'CVR-CTY'], ['name' => 'CV Report Land']);
    $province = Province::firstOrCreate(
        ['code' => 'CVR-PRV'],
        ['name' => 'CV Report Province', 'country_id' => $country->id, 'is_active' => true]
    );
    $zonal = Zonal::firstOrCreate(
        ['code' => 'CVR-ZNL'],
        ['name' => 'CV Report Zone', 'province_id' => $province->id, 'is_active' => true]
    );
    $region = Region::firstOrCreate(
        ['code' => 'CVR-REG'],
        ['name' => 'CV Report Region', 'zonal_id' => $zonal->id, 'is_active' => true]
    );

    return Branch::firstOrCreate(
        ['code' => 'CVR-BR1'],
        [
            'name' => 'CV Report Branch',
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

function cvReportFixture(User $adminUser): array
{
    $directorDesig = cvReportDesignation('Director', 'Director', 'CVR-DIR');
    $managerDesig = cvReportDesignation('Manager', 'Manager', 'CVR-MGR');
    $officerDesig = cvReportDesignation('Officer', 'entry', 'CVR-OFF');
    $salesRepDesig = cvReportDesignation('Sales Rep', 'entry', 'CVR-REP');
    $branch = cvReportBranch();

    // Channel 1: Alpha Channel (Director -> Manager -> Officer)
    $ch1Head = cvReportEmployee([
        'designation_id' => $directorDesig->id,
        'branch_id' => $branch->id,
        'full_name' => 'Alpha Head',
        'employee_code' => 'CVR-CH1-HEAD',
    ]);
    $ch1Manager = cvReportEmployee([
        'designation_id' => $managerDesig->id,
        'reporting_manager_id' => $ch1Head->id,
        'branch_id' => $branch->id,
        'full_name' => 'Alpha Manager',
        'employee_code' => 'CVR-CH1-MGR',
    ]);
    $ch1Officer = cvReportEmployee([
        'designation_id' => $officerDesig->id,
        'reporting_manager_id' => $ch1Manager->id,
        'branch_id' => $branch->id,
        'full_name' => 'Alpha Officer',
        'employee_code' => 'CVR-CH1-OFF',
    ]);

    $ch1HeadUser = cvReportUserForEmployee($ch1Head, 'ch1_head');
    $ch1ManagerUser = cvReportUserForEmployee($ch1Manager, 'ch1_mgr');
    $ch1OfficerUser = cvReportUserForEmployee($ch1Officer, 'ch1_off');

    $channel1 = ChannelWiseEmployment::create([
        'name' => 'Alpha Channel',
        'description' => 'First test channel',
        'is_active' => true,
    ]);
    ChannelHeadHistory::create([
        'channel_wise_employment_id' => $channel1->id,
        'employee_id' => $ch1Head->id,
        'effective_from' => '2026-01-01',
        'changed_by' => $adminUser->id,
    ]);

    // Channel 2: Beta Channel (Head -> Executive)
    $ch2Head = cvReportEmployee([
        'designation_id' => $directorDesig->id,
        'branch_id' => $branch->id,
        'full_name' => 'Beta Head',
        'employee_code' => 'CVR-CH2-HEAD',
    ]);
    $ch2Exec = cvReportEmployee([
        'designation_id' => $officerDesig->id,
        'reporting_manager_id' => $ch2Head->id,
        'branch_id' => $branch->id,
        'full_name' => 'Beta Officer',
        'employee_code' => 'CVR-CH2-OFF',
    ]);

    $ch2HeadUser = cvReportUserForEmployee($ch2Head, 'ch2_head');
    $ch2ExecUser = cvReportUserForEmployee($ch2Exec, 'ch2_off');

    $channel2 = ChannelWiseEmployment::create([
        'name' => 'Beta Channel',
        'description' => 'Second test channel',
        'is_active' => true,
    ]);
    ChannelHeadHistory::create([
        'channel_wise_employment_id' => $channel2->id,
        'employee_id' => $ch2Head->id,
        'effective_from' => '2026-01-01',
        'changed_by' => $adminUser->id,
    ]);

    // Candidates for Channel 1
    cvReportCandidate($ch1HeadUser, $salesRepDesig, CandidateStatus::FINAL_APPROVED, '2026-11-05 10:00:00', $ch1Head);
    cvReportCandidate($ch1ManagerUser, $officerDesig, CandidateStatus::PENDING, '2026-11-10 12:00:00', $ch1Head);
    cvReportCandidate($ch1OfficerUser, $salesRepDesig, CandidateStatus::FIRST_INTERVIEW, '2026-11-15 14:00:00', $ch1Head);
    cvReportCandidate($ch1OfficerUser, $salesRepDesig, CandidateStatus::REJECTED, '2026-10-20 09:00:00', $ch1Head);

    // Candidates for Channel 2
    cvReportCandidate($ch2ExecUser, $officerDesig, CandidateStatus::SECOND_INTERVIEW_PASSED, '2026-11-18 11:00:00', $ch2Head);

    return compact(
        'channel1',
        'channel2',
        'ch1Head',
        'ch1Manager',
        'ch1Officer',
        'ch2Head',
        'ch2Exec',
        'directorDesig',
        'managerDesig',
        'officerDesig',
        'salesRepDesig'
    );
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
    $this->getJson('/api/v1/reports/employee-cv-hierarchy')
        ->assertStatus(401);
});

it('forbids users without employee cv hierarchy report permission', function () {
    $plainUser = User::create([
        'name' => 'No Permission User',
        'username' => 'noperm_cv_report',
        'email' => 'noperm.cvreport@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = JWTAuth::fromUser($plainUser);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/employee-cv-hierarchy')
        ->assertStatus(403);
});

it('allows users granted the new Report Employee CV Hierarchy View permission', function () {
    cvReportFixture($this->user);

    $role = Role::create(['name' => 'CV Report Viewer', 'guard_name' => 'api']);
    $role->givePermissionTo('Report Employee CV Hierarchy View');

    $viewer = User::create([
        'name' => 'CV Report Viewer',
        'username' => 'cv_report_viewer',
        'email' => 'viewer.cvreport@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);
    $viewer->assignRole($role);

    $token = JWTAuth::fromUser($viewer);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/reports/employee-cv-hierarchy')
        ->assertStatus(200)
        ->assertJsonPath('meta.total_cv_count', 5);
});

it('shows all channels with hierarchy and status-wise cv counts by default', function () {
    cvReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-cv-hierarchy');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'status',
            'message',
            'data' => [
                '*' => [
                    'channel' => ['id', 'name', 'description'],
                    'channel_head',
                    'summary' => ['total_employees_count', 'total_users_count', 'matched_count', 'total_cv_count', 'status_counts'],
                    'hierarchy',
                ],
            ],
            'meta' => [
                'total_channels_count',
                'total_employees_count',
                'total_users_count',
                'matched_count',
                'total_cv_count',
                'status_counts',
                'status_labels',
                'filters_applied',
            ],
        ]);

    expect($response->json('meta.total_channels_count'))->toBe(2);
    expect($response->json('meta.total_employees_count'))->toBe(5);
    expect($response->json('meta.total_cv_count'))->toBe(5);
    expect($response->json('meta.status_counts.final_approved'))->toBe(1);
    expect($response->json('meta.status_counts.pending'))->toBe(1);
    expect($response->json('meta.status_counts.1st_interview'))->toBe(1);
    expect($response->json('meta.status_counts.rejected'))->toBe(1);
    expect($response->json('meta.status_counts.2nd_interview_passed'))->toBe(1);

    // Alpha Channel: Head (1 direct, 3 team, 4 total) -> Manager (1 direct, 2 team, 3 total) -> Officer (2 direct, 0 team, 2 total)
    $alphaChannel = $response->json('data.0');
    expect($alphaChannel['channel']['name'])->toBe('Alpha Channel');
    expect($alphaChannel['summary']['total_cv_count'])->toBe(4);

    $headNode = $alphaChannel['hierarchy'][0];
    expect($headNode['full_name'])->toBe('Alpha Head');
    expect($headNode['direct_cv_count'])->toBe(1);
    expect($headNode['team_cv_count'])->toBe(3);
    expect($headNode['total_cv_count'])->toBe(4);
    expect($headNode['direct_status_counts']['final_approved'])->toBe(1);
    expect($headNode['total_status_counts']['pending'])->toBe(1);
    expect($headNode['total_status_counts']['1st_interview'])->toBe(1);
    expect($headNode['total_status_counts']['rejected'])->toBe(1);

    $managerNode = $headNode['children'][0];
    expect($managerNode['full_name'])->toBe('Alpha Manager');
    expect($managerNode['direct_cv_count'])->toBe(1);
    expect($managerNode['team_cv_count'])->toBe(2);
    expect($managerNode['total_cv_count'])->toBe(3);

    $officerNode = $managerNode['children'][0];
    expect($officerNode['full_name'])->toBe('Alpha Officer');
    expect($officerNode['direct_cv_count'])->toBe(2);
    expect($officerNode['total_cv_count'])->toBe(2);
});

it('filters by selected channel showing only that channel hierarchy and status counts', function () {
    $fixture = cvReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-cv-hierarchy?channel_id={$fixture['channel2']->id}");

    $response->assertStatus(200);

    expect($response->json('meta.total_channels_count'))->toBe(1);
    expect($response->json('meta.total_employees_count'))->toBe(2);
    expect($response->json('meta.total_cv_count'))->toBe(1);
    expect($response->json('data.0.channel.name'))->toBe('Beta Channel');
    expect($response->json('data.0.hierarchy.0.full_name'))->toBe('Beta Head');
    expect($response->json('data.0.hierarchy.0.total_cv_count'))->toBe(1);
    expect($response->json('data.0.hierarchy.0.children.0.direct_status_counts.2nd_interview_passed'))->toBe(1);
});

it('filters cv counts by start_date and end_date while preserving employee hierarchy', function () {
    $fixture = cvReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-cv-hierarchy?channel_id={$fixture['channel1']->id}&start_date=2026-11-01&end_date=2026-11-30");

    $response->assertStatus(200);

    // October rejected candidate is excluded, leaving 3 November candidates
    expect($response->json('meta.total_cv_count'))->toBe(3);
    expect($response->json('meta.status_counts.rejected'))->toBe(0);
    expect($response->json('meta.status_counts.1st_interview'))->toBe(1);
    expect($response->json('data.0.hierarchy.0.children.0.children.0.direct_cv_count'))->toBe(1);
});

it('filters by employee designation while keeping hierarchy ancestors', function () {
    $fixture = cvReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-cv-hierarchy?channel_id={$fixture['channel1']->id}&designation_id={$fixture['officerDesig']->id}");

    $response->assertStatus(200);

    $headNode = $response->json('data.0.hierarchy.0');
    expect($headNode['matches_filter'])->toBeFalse();
    expect($headNode['children'][0]['matches_filter'])->toBeFalse();
    expect($headNode['children'][0]['children'][0]['matches_filter'])->toBeTrue();
    expect($response->json('meta.matched_count'))->toBe(1);
});

it('filters cv counts by candidate applied designation and status', function () {
    $fixture = cvReportFixture($this->user);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/employee-cv-hierarchy?candidate_designation_id={$fixture['salesRepDesig']->id}&status=final_approved,1st_interview");

    $response->assertStatus(200);

    expect($response->json('meta.total_cv_count'))->toBe(2);
    expect($response->json('meta.status_counts.final_approved'))->toBe(1);
    expect($response->json('meta.status_counts.1st_interview'))->toBe(1);
    expect($response->json('meta.status_counts.rejected'))->toBe(0);
    expect($response->json('data.1.summary.total_cv_count'))->toBe(0);
});

it('validates date range order and invalid status values', function () {
    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-cv-hierarchy?start_date=2026-11-30&end_date=2026-11-01&status=unknown_status')
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});

it('handles channels without an active head gracefully', function () {
    ChannelWiseEmployment::create([
        'name' => 'Headless Channel',
        'is_active' => true,
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/employee-cv-hierarchy');

    $response->assertStatus(200);
    expect($response->json('data.0.channel.name'))->toBe('Headless Channel');
    expect($response->json('data.0.channel_head'))->toBeNull();
    expect($response->json('data.0.hierarchy'))->toBe([]);
    expect($response->json('data.0.summary.total_cv_count'))->toBe(0);
});
