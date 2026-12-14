<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => 'PermissionsSeeder']);
    Mail::fake();

    $this->user = User::firstOrCreate(
        ['email' => 'staff-desig-admin@test.com'],
        [
            'name' => 'Staff Designation Admin',
            'username' => 'staff_desig_admin',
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

    $this->department = Department::firstOrCreate(
        ['name' => 'Staff Designation Department'],
        ['code' => 'SD-DEPT', 'is_active' => true]
    );

    $this->juniorDesignation = Designation::firstOrCreate(
        ['code' => 'SD-JUN'],
        ['name' => 'Junior Officer', 'department_id' => $this->department->id, 'level' => 'entry', 'is_active' => true]
    );

    $this->seniorDesignation = Designation::firstOrCreate(
        ['code' => 'SD-SNR'],
        ['name' => 'Senior Officer', 'department_id' => $this->department->id, 'level' => 'senior', 'is_active' => true]
    );
});

function staffUserPayload(array $overrides = []): array
{
    static $sequence = 0;
    $sequence++;

    return array_merge([
        'name' => "Staff{$sequence} Member{$sequence}",
        'user_type' => 'staff',
        'role' => 'Super Admin',
        'employee_code' => "SD-EMP-{$sequence}",
        'id_number' => "SD-NIC-{$sequence}",
        'email' => "staff-desig-{$sequence}@test.local",
        'designation_id' => 0, // set per test
    ], $overrides);
}

function createStaffUser(object $test, Designation $designation, array $overrides = []): array
{
    $response = $test->withHeader('Authorization', "Bearer {$test->token}")
        ->postJson('/api/v1/users', staffUserPayload(array_merge([
            'designation_id' => $designation->id,
        ], $overrides)));

    $response->assertStatus(201);

    return [
        'user_id' => $response->json('data.id'),
        'employee_id' => $response->json('data.employee_id'),
    ];
}

it('creates a baseline designation history when a staff user is created', function () {
    ['employee_id' => $employeeId] = createStaffUser($this, $this->juniorDesignation);

    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'change_type' => 'appointment',
        'effective_to' => null,
    ]);

    // department is derived from the designation
    $this->assertDatabaseHas('employees', [
        'id' => $employeeId,
        'department_id' => $this->department->id,
    ]);
});

it('records a designation change when the staff user designation is updated', function () {
    ['user_id' => $userId, 'employee_id' => $employeeId] = createStaffUser($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/users/{$userId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_change_reason' => 'Annual promotion',
            'designation_effective_from' => '2030-01-15',
        ]);

    $response->assertStatus(200)
        ->assertJson(['status' => 'success']);

    // New active record
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->seniorDesignation->id,
        'change_type' => 'promotion',
        'effective_from' => '2030-01-15',
        'effective_to' => null,
        'reason' => 'Annual promotion',
    ]);

    // Previous record closed the day before
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'effective_to' => '2030-01-14',
    ]);
});

it('auto-detects promotion when no change type is provided on a staff user update', function () {
    ['user_id' => $userId, 'employee_id' => $employeeId] = createStaffUser($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/users/{$userId}", [
            'designation_id' => $this->seniorDesignation->id,
        ]);

    $response->assertStatus(200);

    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->seniorDesignation->id,
        'change_type' => 'promotion',
        'effective_to' => null,
    ]);
});

it('does not create a history record when the staff user designation is unchanged', function () {
    ['user_id' => $userId, 'employee_id' => $employeeId] = createStaffUser($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/users/{$userId}", [
            'name' => 'Renamed Staff Member',
        ]);

    $response->assertStatus(200);

    $this->assertDatabaseCount('employee_designation_histories', 1);
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'change_type' => 'appointment',
    ]);
});

it('creates a baseline designation history when an admin user is converted to staff', function () {
    $sequence = now()->format('His');
    $adminResponse = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/users', [
            'name' => 'Admin Converted Member',
            'username' => "admin-converted-{$sequence}",
            'email' => "admin-converted-{$sequence}@test.local",
            'password' => 'Password1!',
            'user_type' => 'admin',
            'role' => 'Super Admin',
        ]);

    $adminResponse->assertStatus(201);
    $adminUserId = $adminResponse->json('data.id');

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/users/{$adminUserId}", [
            'user_type' => 'staff',
            'name' => 'Converted Staff Member',
            'employee_code' => "SD-CONV-{$sequence}",
            'id_number' => "SD-CONV-NIC-{$sequence}",
            'designation_id' => $this->juniorDesignation->id,
        ]);

    $response->assertStatus(200);

    $employeeId = User::find($adminUserId)->employee_id;

    expect($employeeId)->not->toBeNull();

    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'change_type' => 'appointment',
        'effective_to' => null,
    ]);
});

it('returns the designation history timeline for a staff-created employee', function () {
    ['user_id' => $userId, 'employee_id' => $employeeId] = createStaffUser($this, $this->juniorDesignation);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/users/{$userId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_effective_from' => '2030-01-15',
        ])
        ->assertStatus(200);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/employees/{$employeeId}/designation-history");

    $response->assertStatus(200)
        ->assertJson(['status' => 'success']);

    $histories = $response->json('data.histories');

    expect($histories)->toHaveCount(2);

    expect($histories[0]['change_type'])->toBe('promotion');
    expect($histories[0]['designation']['id'])->toBe($this->seniorDesignation->id);
    expect($histories[0]['previous_designation']['id'])->toBe($this->juniorDesignation->id);

    expect($histories[1]['change_type'])->toBe('appointment');
    expect($histories[1]['previous_designation'])->toBeNull();
});
