<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => 'PermissionsSeeder']);

    $this->user = User::firstOrCreate(
        ['email' => 'desig-history-admin@test.com'],
        [
            'name' => 'Designation History Admin',
            'username' => 'desig_history_admin',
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
        ['name' => 'Designation History Department'],
        ['code' => 'DH-DEPT', 'is_active' => true]
    );

    $this->juniorDesignation = Designation::firstOrCreate(
        ['code' => 'DH-JUN'],
        ['name' => 'Junior Officer', 'department_id' => $this->department->id, 'level' => 'entry', 'is_active' => true]
    );

    $this->seniorDesignation = Designation::firstOrCreate(
        ['code' => 'DH-SNR'],
        ['name' => 'Senior Officer', 'department_id' => $this->department->id, 'level' => 'senior', 'is_active' => true]
    );
});

function desigHistoryEmployeePayload(array $overrides = []): array
{
    static $sequence = 0;
    $sequence++;

    return array_merge([
        'f_name' => "Desig{$sequence}",
        'l_name' => "History{$sequence}",
        'full_name' => "Desig{$sequence} History{$sequence}",
        'name_with_initials' => "D{$sequence} H{$sequence}",
        'employee_code' => "DH-EMP-{$sequence}",
        'designation_id' => 0, // set per test
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => "DH-NIC-{$sequence}",
        'email' => "desig-history-{$sequence}@test.local",
        'start_date' => '2025-01-01',
        'is_active' => true,
    ], $overrides);
}

function createDesigHistoryEmployee(object $test, Designation $designation, array $overrides = []): int
{
    $response = $test->withHeader('Authorization', "Bearer {$test->token}")
        ->postJson('/api/v1/employees', desigHistoryEmployeePayload(array_merge([
            'designation_id' => $designation->id,
        ], $overrides)));

    $response->assertStatus(201);

    return $response->json('data.id');
}

it('creates a baseline designation history when an employee is created', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'change_type' => 'appointment',
        'effective_from' => '2025-01-01',
        'effective_to' => null,
    ]);
});

it('records a designation change when the employee designation is updated', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_change_reason' => 'Annual promotion',
            'designation_effective_from' => '2026-01-15',
        ]);

    $response->assertStatus(200)
        ->assertJson(['status' => 'success']);

    // New active record
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->seniorDesignation->id,
        'change_type' => 'promotion',
        'effective_from' => '2026-01-15',
        'effective_to' => null,
        'reason' => 'Annual promotion',
    ]);

    // Previous record closed the day before
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'effective_to' => '2026-01-14',
    ]);
});

it('auto-detects promotion when no change type is provided', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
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

it('does not create a history record when the designation is unchanged', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
            'full_name' => 'Renamed Employee',
        ]);

    $response->assertStatus(200);

    $this->assertDatabaseCount('employee_designation_histories', 1);
    $this->assertDatabaseHas('employee_designation_histories', [
        'employee_id' => $employeeId,
        'designation_id' => $this->juniorDesignation->id,
        'change_type' => 'appointment',
    ]);
});

it('returns the designation history timeline for an employee', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_effective_from' => '2026-01-15',
        ])
        ->assertStatus(200);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/employees/{$employeeId}/designation-history");

    $response->assertStatus(200)
        ->assertJson(['status' => 'success']);

    $histories = $response->json('data.histories');

    expect($histories)->toHaveCount(2);

    // Newest first: promotion row on top with previous designation attached
    expect($histories[0]['change_type'])->toBe('promotion');
    expect($histories[0]['designation']['id'])->toBe($this->seniorDesignation->id);
    expect($histories[0]['previous_designation']['id'])->toBe($this->juniorDesignation->id);

    expect($histories[1]['change_type'])->toBe('appointment');
    expect($histories[1]['previous_designation'])->toBeNull();
});

it('returns 404 when requesting designation history of a nonexistent employee', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/employees/999999/designation-history');

    $response->assertStatus(404)
        ->assertJson([
            'status' => 'error',
            'message' => 'Employee not found',
        ]);
});

it('returns the designation change report', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_change_reason' => 'Annual promotion',
            'designation_effective_from' => '2026-01-15',
        ])
        ->assertStatus(200);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-change');

    $response->assertStatus(200)
        ->assertJson(['status' => 'success'])
        ->assertJsonStructure([
            'status',
            'message',
            'data',
            'meta' => [
                'total_count',
                'matched_count',
                'promotions_count',
                'change_type_counts',
                'filters_applied',
            ],
        ]);

    $promotionRow = collect($response->json('data'))->firstWhere('change_type', 'promotion');

    expect($promotionRow)->not->toBeNull();
    expect($promotionRow['employee']['id'])->toBe($employeeId);
    expect($promotionRow['from_designation']['id'])->toBe($this->juniorDesignation->id);
    expect($promotionRow['to_designation']['id'])->toBe($this->seniorDesignation->id);
    expect($promotionRow['changed_by']['id'])->toBe($this->user->id);

    expect($response->json('meta.promotions_count'))->toBe(1);
});

it('filters the designation change report by change type', function () {
    $employeeId = createDesigHistoryEmployee($this, $this->juniorDesignation);

    $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employeeId}", [
            'designation_id' => $this->seniorDesignation->id,
            'designation_change_type' => 'promotion',
            'designation_effective_from' => '2026-01-15',
        ])
        ->assertStatus(200);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-change?change_type=promotion');

    $response->assertStatus(200);

    expect(collect($response->json('data'))->pluck('change_type')->unique()->all())->toBe(['promotion']);

    $appointmentResponse = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/reports/designation-change?change_type=appointment');

    $appointmentResponse->assertStatus(200);

    expect(collect($appointmentResponse->json('data'))->pluck('change_type')->unique()->all())->toBe(['appointment']);
});
