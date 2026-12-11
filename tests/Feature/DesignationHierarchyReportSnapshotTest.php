<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\ReportSnapshot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

function snapDhDepartment(): Department
{
    return Department::firstOrCreate(
        ['code' => 'SNAP-DEPT'],
        ['name' => 'Snapshot Department', 'is_active' => true]
    );
}

function snapDhDesignation(string $name, string $level, string $code, int $requiredCount): Designation
{
    return Designation::firstOrCreate(
        ['code' => $code],
        [
            'department_id' => snapDhDepartment()->id,
            'name' => $name,
            'level' => $level,
            'required_count' => $requiredCount,
            'is_active' => true,
        ]
    );
}

function snapDhEmployee(array $overrides = []): Employee
{
    static $sequence = 0;
    $sequence++;

    return Employee::create(array_merge([
        'f_name' => "SnapDh{$sequence}",
        'l_name' => "Employee{$sequence}",
        'full_name' => "SnapDh{$sequence} Employee{$sequence}",
        'name_with_initials' => "SD{$sequence} E{$sequence}",
        'employee_code' => "SNAP-EMP-{$sequence}",
        'designation_id' => snapDhDesignation('Officer', 'entry', 'SNAP-OFC', 10)->id,
        'department_id' => snapDhDepartment()->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => "SNAP-NIC-{$sequence}",
        'date_of_birth' => '1990-01-01',
        'email' => "snap-dh-{$sequence}@test.local",
        'start_date' => '2025-01-01',
        'is_active' => true,
    ], $overrides));
}

function snapDhFixture(): array
{
    $bmDesignation = snapDhDesignation('Branch Manager', 'Manager', 'SNAP-BM', 4);
    $officerDesignation = snapDhDesignation('Officer', 'entry', 'SNAP-OFC', 10);

    $bm = snapDhEmployee([
        'designation_id' => $bmDesignation->id,
        'full_name' => 'Snapshot BM',
        'employee_code' => 'SNAP-BM-001',
        'id_number' => 'SNAP-NIC-BM-001',
        'email' => 'bm.snap@test.local',
    ]);

    $officer = snapDhEmployee([
        'designation_id' => $officerDesignation->id,
        'reporting_manager_id' => $bm->id,
        'full_name' => 'Snapshot Officer',
        'employee_code' => 'SNAP-OFC-001',
        'id_number' => 'SNAP-NIC-OFC-001',
        'email' => 'officer.snap@test.local',
    ]);

    return compact('bm', 'officer');
}

function snapDhGrantPermission(User $user, string $permissionName, string $roleName): void
{
    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'api']);
    $role->givePermissionTo($permissionName);
    $user->assignRole($role);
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

it('requires authentication to create a snapshot', function () {
    $this->postJson('/api/v1/report-snapshots')
        ->assertStatus(401);
});

it('requires authentication to list snapshots', function () {
    $this->getJson('/api/v1/report-snapshots')
        ->assertStatus(401);
});

it('forbids snapshot creation without the create permission', function () {
    $plainUser = User::create([
        'name' => 'No Snapshot Permission',
        'username' => 'snap_noperm',
        'email' => 'noperm.snap@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = JWTAuth::fromUser($plainUser);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/report-snapshots')
        ->assertStatus(403);
});

it('forbids snapshot listing without the view permission', function () {
    $plainUser = User::create([
        'name' => 'No Snapshot View Permission',
        'username' => 'snap_noview',
        'email' => 'noview.snap@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = JWTAuth::fromUser($plainUser);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/report-snapshots')
        ->assertStatus(403);
});

it('allows users granted the Report Designation Snapshot View permission to list', function () {
    $viewer = User::create([
        'name' => 'Snapshot Viewer',
        'username' => 'snap_viewer',
        'email' => 'viewer.snap@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);
    snapDhGrantPermission($viewer, 'Report Designation Snapshot View', 'Snapshot Viewer Role');

    $token = JWTAuth::fromUser($viewer);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/report-snapshots')
        ->assertStatus(200)
        ->assertJsonPath('meta.total_count', 0);
});

it('creates a snapshot whose payload matches the live report', function () {
    $fixture = snapDhFixture();

    $query = "employee_id={$fixture['bm']->id}&months=3&title=BM monthly view";

    $created = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson("/api/v1/report-snapshots?{$query}");

    $created->assertStatus(201)
        ->assertJsonPath('data.title', 'BM monthly view')
        ->assertJsonPath('data.report_type', 'designation_hierarchy')
        ->assertJsonPath('data.root_employee.id', $fixture['bm']->id);

    // Create response is lean — no payload
    expect($created->json('data'))->not->toHaveKey('payload');
    expect($created->json('data.summary.total_employees_count'))->toBe(2);

    $snapshotId = $created->json('data.id');
    $snapshot = ReportSnapshot::find($snapshotId);
    expect($snapshot)->not->toBeNull();
    expect($snapshot->created_by)->toBe($this->user->id);
    expect($snapshot->as_of_date->format('Y-m-d'))->toBe(now()->format('Y-m-d'));

    // Stored payload must equal the live report output
    $live = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/reports/designation-hierarchy?{$query}");

    $live->assertStatus(200);

    $shown = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/report-snapshots/{$snapshotId}");

    $shown->assertStatus(200)
        ->assertJsonPath('data.title', 'BM monthly view');

    expect($shown->json('data.payload.data'))->toBe($live->json('data'));
    expect($shown->json('data.payload.meta.filters_applied'))->toBe($snapshot->filters);
    expect($shown->json('data.payload.meta.total_employees_count'))->toBe(2);
});

it('generates a default title when none is supplied', function () {
    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/report-snapshots')
        ->assertStatus(201);

    $title = ReportSnapshot::first()->title;
    expect($title)->not->toBeNull();
    expect($title)->toContain('Full organization');
});

it('lists snapshots lean with pagination and filters', function () {
    $fixture = snapDhFixture();

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson("/api/v1/report-snapshots?employee_id={$fixture['bm']->id}&title=Alpha snapshot")
        ->assertStatus(201);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/report-snapshots?title=Beta snapshot')
        ->assertStatus(201);

    // Full list
    $list = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/report-snapshots');

    $list->assertStatus(200)
        ->assertJsonPath('meta.total_count', 2)
        ->assertJsonPath('meta.current_page', 1);

    expect($list->json('data'))->toHaveCount(2);
    foreach ($list->json('data') as $row) {
        expect($row)->toHaveKeys(['id', 'title', 'filters', 'summary', 'created_by', 'created_at']);
        expect($row)->not->toHaveKey('payload');
    }

    // Search by title
    $search = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/report-snapshots?search=Alpha');
    $search->assertStatus(200)->assertJsonPath('meta.total_count', 1);
    expect($search->json('data.0.title'))->toBe('Alpha snapshot');

    // Filter by root employee
    $byRoot = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/report-snapshots?root_employee_id={$fixture['bm']->id}");
    $byRoot->assertStatus(200)->assertJsonPath('meta.total_count', 1);

    // Filter by as_of_date range
    $today = now()->format('Y-m-d');
    $byDate = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/report-snapshots?as_of_date_from={$today}&as_of_date_to={$today}");
    $byDate->assertStatus(200)->assertJsonPath('meta.total_count', 2);

    // Outside range -> empty
    $outside = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/report-snapshots?as_of_date_from=2020-01-01&as_of_date_to=2020-12-31');
    $outside->assertStatus(200)->assertJsonPath('meta.total_count', 0);
});

it('returns 404 for an unknown snapshot', function () {
    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/report-snapshots/999999')
        ->assertStatus(404)
        ->assertJsonPath('message', 'Snapshot not found.');
});

it('allows the creator to delete their own snapshot', function () {
    $created = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/report-snapshots?title=Deletable');

    $snapshotId = $created->json('data.id');

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->deleteJson("/api/v1/report-snapshots/{$snapshotId}")
        ->assertStatus(200)
        ->assertJsonPath('status', 'success');

    expect(ReportSnapshot::find($snapshotId))->toBeNull();

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/report-snapshots/{$snapshotId}")
        ->assertStatus(404);
});

it('allows Super Admin to delete snapshots created by others', function () {
    $created = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/report-snapshots?title=Other users snap');
    $snapshotId = $created->json('data.id');

    $otherUser = User::create([
        'name' => 'Other Creator',
        'username' => 'snap_other_creator',
        'email' => 'other.creator.snap@test.local',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
    ]);
    snapDhGrantPermission($otherUser, 'Report Designation Snapshot Create', 'Snapshot Create Role Other');
    $otherToken = JWTAuth::fromUser($otherUser);

    // Creator is the admin; other user with Create permission gets 403
    $this->withHeader('Authorization', "Bearer {$otherToken}")
        ->deleteJson("/api/v1/report-snapshots/{$snapshotId}")
        ->assertStatus(403);

    expect(ReportSnapshot::find($snapshotId))->not->toBeNull();

    // Super Admin (not the creator) can delete it
    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->deleteJson("/api/v1/report-snapshots/{$snapshotId}")
        ->assertStatus(200);

    expect(ReportSnapshot::find($snapshotId))->toBeNull();
});

it('validates snapshot filters', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/report-snapshots?months=99');

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});
