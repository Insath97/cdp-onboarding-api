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

    $this->department = Department::firstOrCreate(
        ['name' => 'Test Department'],
        ['code' => 'TEST-DEPT', 'is_active' => true]
    );

    $this->designation = Designation::firstOrCreate(
        ['name' => 'Test Designation'],
        ['code' => 'TEST-DESIG', 'department_id' => $this->department->id, 'level' => 'mid', 'is_active' => true]
    );
});

function makeEmployeePayload(array $overrides = []): array
{
    return array_merge([
        'f_name' => 'John',
        'l_name' => 'Doe',
        'full_name' => 'John Doe',
        'name_with_initials' => 'J. Doe',
        'employee_code' => 'EMP-TEST-001',
        'designation_id' => 0, // set in test
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => '990101001001',
        'email' => 'john.doe@test.com',
        'is_active' => true,
    ], $overrides);
}

it('can list employees with authentication', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/employees');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'data',
                'current_page',
            ],
        ]);
});

it('can create an employee', function () {
    $payload = makeEmployeePayload(['designation_id' => $this->designation->id]);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/employees', $payload);

    $response->assertStatus(201)
        ->assertJson([
            'status' => 'success',
            'message' => 'Employee created successfully',
        ]);

    $this->assertDatabaseHas('employees', [
        'employee_code' => 'EMP-TEST-001',
        'full_name' => 'John Doe',
    ]);
});

it('fails validation when creating an employee without required fields', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/employees', []);

    $response->assertStatus(422)
        ->assertJsonStructure([
            'message',
            'errors',
        ]);
});

it('fails validation when creating an employee with duplicate employee code', function () {
    Employee::create(makeEmployeePayload(['designation_id' => $this->designation->id]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/employees', makeEmployeePayload([
            'designation_id' => $this->designation->id,
            'id_number' => '990101001002',
            'email' => 'different@test.com',
        ]));

    $response->assertStatus(422)
        ->assertJsonStructure([
            'message',
            'errors',
        ]);
});

it('can get a single employee', function () {
    $employee = Employee::create(makeEmployeePayload(['designation_id' => $this->designation->id]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/employees/{$employee->id}");

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
            'data' => [
                'id' => $employee->id,
                'full_name' => 'John Doe',
            ],
        ]);
});

it('returns 404 when employee not found', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/employees/999999');

    $response->assertStatus(404)
        ->assertJson([
            'status' => 'error',
            'message' => 'Employee not found',
        ]);
});

it('can update an employee', function () {
    $employee = Employee::create(makeEmployeePayload(['designation_id' => $this->designation->id]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/employees/{$employee->id}", [
            'f_name' => 'Jane',
            'full_name' => 'Jane Doe',
        ]);

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
            'data' => [
                'f_name' => 'Jane',
                'full_name' => 'Jane Doe',
            ],
        ]);

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'f_name' => 'Jane',
    ]);
});

it('can delete an employee as super admin', function () {
    $employee = Employee::create(makeEmployeePayload(['designation_id' => $this->designation->id]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->deleteJson("/api/v1/employees/{$employee->id}");

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
            'message' => 'Employee deleted successfully',
        ]);

    $this->assertDatabaseMissing('employees', [
        'id' => $employee->id,
    ]);
});

it('can get active list of employees', function () {
    Employee::create(makeEmployeePayload([
        'designation_id' => $this->designation->id,
        'employee_code' => 'EMP-ACTIVE-001',
        'id_number' => '990101001003',
        'email' => 'active@test.com',
        'is_active' => true,
    ]));

    Employee::create(makeEmployeePayload([
        'designation_id' => $this->designation->id,
        'employee_code' => 'EMP-INACTIVE-001',
        'id_number' => '990101001004',
        'email' => 'inactive@test.com',
        'is_active' => false,
    ]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson('/api/v1/employees/list');

    $response->assertStatus(200)
        ->assertJson(['status' => 'success']);

    $data = $response->json('data');
    $codes = collect($data)->pluck('employee_code');

    expect($codes->contains('EMP-ACTIVE-001'))->toBeTrue();
    expect($codes->contains('EMP-INACTIVE-001'))->toBeFalse();
});

it('can filter active list by department', function () {
    $otherDepartment = Department::firstOrCreate(
        ['name' => 'Other Test Department'],
        ['code' => 'OTHER-DEPT', 'is_active' => true]
    );

    $otherDesignation = Designation::firstOrCreate(
        ['name' => 'Other Test Designation'],
        ['code' => 'OTHER-DESIG', 'department_id' => $otherDepartment->id, 'level' => 'mid', 'is_active' => true]
    );

    Employee::create(makeEmployeePayload([
        'designation_id' => $this->designation->id,
        'employee_code' => 'EMP-DEPT-A',
        'id_number' => '990101001005',
        'email' => 'dept-a@test.com',
        'department_id' => $this->department->id,
        'is_active' => true,
    ]));

    Employee::create(makeEmployeePayload([
        'designation_id' => $otherDesignation->id,
        'employee_code' => 'EMP-DEPT-B',
        'id_number' => '990101001006',
        'email' => 'dept-b@test.com',
        'department_id' => $otherDepartment->id,
        'is_active' => true,
    ]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/employees/list?department_id={$this->department->id}");

    $response->assertStatus(200);

    $data = $response->json('data');
    $codes = collect($data)->pluck('employee_code');

    expect($codes->contains('EMP-DEPT-A'))->toBeTrue();
    expect($codes->contains('EMP-DEPT-B'))->toBeFalse();
});

it('can toggle employee status', function () {
    $employee = Employee::create(makeEmployeePayload(['designation_id' => $this->designation->id]));

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->patchJson("/api/v1/employees/{$employee->id}/toggle-status");

    $response->assertStatus(200)
        ->assertJson([
            'status' => 'success',
            'data' => [
                'id' => $employee->id,
                'is_active' => false,
            ],
        ]);

    expect($employee->fresh()->is_active)->toBeFalse();
});

it('returns 404 when toggling status of nonexistent employee', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->patchJson('/api/v1/employees/999999/toggle-status');

    $response->assertStatus(404)
        ->assertJson([
            'status' => 'error',
            'message' => 'Employee not found',
        ]);
});
