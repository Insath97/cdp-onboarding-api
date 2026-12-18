<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['giam.integration_key' => 'giam-test-secret']);
    $this->giamRole = Role::firstOrCreate(['name' => 'Giam Tester', 'guard_name' => 'api']);
});

function giamBearer(): array
{
    return ['Authorization' => 'Bearer giam-test-secret'];
}

function giamMakeEmployee(string $code): Employee
{
    $department = Department::firstOrCreate(['code' => 'OPS'], ['name' => 'Ops']);
    $designation = Designation::firstOrCreate(
        ['code' => 'EXE'],
        ['name' => 'Exec', 'department_id' => $department->id, 'level' => 'senior', 'is_active' => 1]
    );

    return Employee::create([
        'f_name' => 'Test', 'l_name' => 'Employee', 'full_name' => 'Test Employee',
        'name_with_initials' => 'T. Employee',
        'employee_code' => $code, 'designation_id' => $designation->id,
        'id_number' => '1990'.str_pad((string) (crc32($code) % 1000000000), 9, '0', STR_PAD_LEFT),
        'email' => strtolower($code).'@cdp.lk', 'phone_primary' => '0771234567',
        'employee_type' => 'permanent', 'id_type' => 'nic',
        'date_of_birth' => '1990-05-20', 'is_active' => true,
    ]);
}

it('rejects integration calls without the bearer secret', function () {
    $this->getJson('/api/giam/integration/health-check')->assertStatus(401);
    $this->withHeaders(['Authorization' => 'Bearer wrong'])
        ->getJson('/api/giam/integration/health-check')->assertStatus(401);
});

it('fails closed when the integration key is not configured', function () {
    config(['giam.integration_key' => '']);

    $this->withHeaders(['Authorization' => 'Bearer anything'])
        ->getJson('/api/giam/integration/health-check')->assertStatus(401);
});

it('accepts the secret via X-API-Key header too', function () {
    $this->withHeaders(['X-API-Key' => 'giam-test-secret'])
        ->getJson('/api/giam/integration/health-check')
        ->assertOk()
        ->assertJson(['status' => 'healthy', 'project' => 'ONBOARDING']);
});

it('exposes roles and permissions from access-definition', function () {
    $this->withHeaders(giamBearer())
        ->getJson('/api/giam/integration/access-definition')
        ->assertOk()
        ->assertJsonPath('roles.0.id', (string) $this->giamRole->id)
        ->assertJsonPath('roles.0.name', 'Giam Tester');
});

it('creates a GIAM user, links the employee, and syncs roles by id', function () {
    $employee = giamMakeEmployee('EMP100');

    $this->withHeaders(giamBearer())
        ->postJson('/api/giam/integration/users', [
            'giam_user_id' => 501,
            'username' => 'giam.user',
            'email' => 'giam.user@cdp.lk',
            'name' => 'Giam User',
            'employee_code' => 'EMP100',
            'roles' => [(string) $this->giamRole->id],
        ])
        ->assertOk()
        ->assertJsonPath('data.giam_user_id', 501);

    $user = User::where('giam_user_id', 501)->firstOrFail();
    expect($user->identity_source)->toBe('giam')
        ->and($user->employee_code)->toBe('EMP100')
        ->and($user->employee_id)->toBe($employee->id)
        ->and($user->user_type)->toBe('staff')
        ->and($user->can_login)->toBeTrue()
        ->and($user->hasRole('Giam Tester'))->toBeTrue();
});

it('updates an existing GIAM user instead of duplicating, and accepts role names', function () {
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 502, 'username' => 'first.name',
    ])->assertOk();

    $this->withHeaders(giamBearer())
        ->putJson('/api/giam/integration/users/502', [
            'username' => 'renamed.user', 'email' => 'renamed@cdp.lk', 'roles' => ['Giam Tester'],
        ])
        ->assertOk();

    expect(User::where('giam_user_id', 502)->count())->toBe(1)
        ->and(User::where('giam_user_id', 502)->first()->username)->toBe('renamed.user')
        ->and(User::where('giam_user_id', 502)->first()->hasRole('Giam Tester'))->toBeTrue();
});

it('returns 409 when a different local user owns the username or email', function () {
    User::create([
        'name' => 'Local', 'username' => 'local.user', 'email' => 'local@cdp.lk',
        'password' => bcrypt('password'), 'user_type' => 'staff',
    ]);

    // New GIAM user colliding with a local user.
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 503, 'username' => 'local.user',
    ])->assertStatus(409);

    // Existing GIAM user being renamed into a collision (must not 500).
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 504, 'username' => 'giam.ok',
    ])->assertOk();
    $this->withHeaders(giamBearer())->putJson('/api/giam/integration/users/504', [
        'username' => 'giam.ok', 'email' => 'local@cdp.lk',
    ])->assertStatus(409);
});

it('rejects unknown roles with 422', function () {
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 505, 'username' => 'bad.role', 'roles' => ['999999'],
    ])->assertStatus(422);
});

it('grants access, revokes it, and toggles status flags independently', function () {
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 506, 'username' => 'access.user',
    ])->assertOk();

    $this->withHeaders(giamBearer())
        ->patchJson('/api/giam/integration/users/506/access', ['roles' => [$this->giamRole->id]])
        ->assertOk()
        ->assertJsonPath('roles.0', 'Giam Tester');

    // Status: only can_login sent -> is_active must stay untouched.
    $this->withHeaders(giamBearer())
        ->postJson('/api/giam/integration/users/506/status', ['can_login' => false])
        ->assertOk();
    $user = User::where('giam_user_id', 506)->first();
    expect($user->can_login)->toBeFalse()->and($user->is_active)->toBeTrue();

    $this->withHeaders(giamBearer())
        ->deleteJson('/api/giam/integration/users/506/access')
        ->assertOk();
    expect($user->fresh()->getRoleNames())->toBeEmpty()
        ->and($user->fresh()->can_login)->toBeFalse();
});

it('returns 404 for unknown GIAM users on access endpoints', function () {
    $this->withHeaders(giamBearer())
        ->patchJson('/api/giam/integration/users/999999/access', ['roles' => []])
        ->assertStatus(404);
});

it('accepts only bcrypt hashes on the credential endpoint', function () {
    $this->withHeaders(giamBearer())->postJson('/api/giam/integration/users', [
        'giam_user_id' => 507, 'username' => 'cred.user',
    ])->assertOk();

    $this->withHeaders(giamBearer())->putJson('/api/giam/integration/users/507/credential', [
        'password_verifier' => 'plain-password',
    ])->assertStatus(422);

    $hash = bcrypt('giam-provided-password');
    $this->withHeaders(giamBearer())->putJson('/api/giam/integration/users/507/credential', [
        'password_verifier' => $hash,
    ])->assertOk();

    $user = User::where('giam_user_id', 507)->first();
    expect($user->password)->toBe($hash)
        ->and(\Illuminate\Support\Facades\Hash::check('giam-provided-password', $user->password))->toBeTrue();
});
