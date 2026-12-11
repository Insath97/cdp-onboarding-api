<?php

use App\Models\Department;
use App\Models\Designation;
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

    $this->department = Department::create([
        'name' => 'Test Department',
        'code' => 'TD01',
        'is_active' => true,
    ]);
});

function designationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Test Designation',
        'code' => 'TD01',
        'department_id' => 1,
        'level' => 'mid',
        'is_active' => true,
    ], $overrides);
}

it('can create a designation with required_count', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/designations', designationPayload([
            'department_id' => $this->department->id,
            'code' => 'DIR01',
            'required_count' => 5,
        ]));

    $response->assertStatus(201)
        ->assertJson(['data' => ['required_count' => 5]]);
});

it('defaults required_count to 0 when not provided', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/designations', designationPayload([
            'department_id' => $this->department->id,
            'code' => 'DIR02',
        ]));

    $response->assertStatus(201)
        ->assertJson(['data' => ['required_count' => 0]]);
});

it('can update required_count', function () {
    $designation = Designation::create([
        'name' => 'Updatable Designation',
        'code' => 'DIR03',
        'department_id' => $this->department->id,
        'level' => 'senior',
        'required_count' => 3,
        'is_active' => true,
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->putJson("/api/v1/designations/{$designation->id}", [
            'required_count' => 12,
        ]);

    $response->assertStatus(200)
        ->assertJson(['data' => ['required_count' => 12]]);

    expect($designation->fresh()->required_count)->toBe(12);
});

it('rejects a negative required_count', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->postJson('/api/v1/designations', designationPayload([
            'department_id' => $this->department->id,
            'code' => 'DIR04',
            'required_count' => -1,
        ]));

    $response->assertStatus(422);

    $errors = collect($response->json('errors'));
    expect($errors->pluck('field')->contains('required_count'))->toBeTrue();
});

it('returns required_count when retrieving a designation', function () {
    $designation = Designation::create([
        'name' => 'Shown Designation',
        'code' => 'DIR05',
        'department_id' => $this->department->id,
        'level' => 'lead',
        'required_count' => 7,
        'is_active' => true,
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->token}")
        ->getJson("/api/v1/designations/{$designation->id}");

    $response->assertStatus(200)
        ->assertJson(['data' => ['required_count' => 7]]);
});
