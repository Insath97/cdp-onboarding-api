<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'giam.base_url' => 'https://api-hub.cdp.lk',
        'giam.client_id' => 'onboarding-client',
        'giam.client_secret' => 'giam-client-secret',
    ]);
    $this->ssoRole = Role::firstOrCreate(['name' => 'Giam Sso Tester', 'guard_name' => 'api']);
});

function giamSsoMakeUser(array $overrides = []): User
{
    $user = User::create(array_merge([
        'name' => 'Sso User',
        'username' => 'sso.user',
        'email' => 'sso.user@cdp.lk',
        'password' => bcrypt('unused-password'),
        'user_type' => 'staff',
        'is_active' => true,
        'can_login' => true,
        'giam_user_id' => 601,
        'identity_source' => 'giam',
    ], $overrides));
    $user->assignRole('Giam Sso Tester');

    return $user;
}

function giamFakeTokenExchange(int $status, array $body): void
{
    Http::fake([
        'api-hub.cdp.lk/api/v1/sso/token' => Http::response($body, $status),
    ]);
}

it('exchanges a valid code for a JWT, sets the auth cookie, and stamps last login', function () {
    $user = giamSsoMakeUser();
    giamFakeTokenExchange(200, ['user' => ['giam_user_id' => 601]]);

    $response = $this->postJson('/api/v1/sso/exchange', ['code' => 'valid-code'])
        ->assertOk()
        ->assertJsonStructure(['token', 'token_type', 'user' => ['id', 'name', 'roles', 'permissions']])
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.roles.0', 'Giam Sso Tester')
        ->assertCookie('auth_token');

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://api-hub.cdp.lk/api/v1/sso/token'
        && $r['code'] === 'valid-code'
        && $r['client_id'] === 'onboarding-client'
        && $r['client_secret'] === 'giam-client-secret');

    expect($user->fresh()->last_login_at)->not->toBeNull();

    // The issued token must authenticate against the existing protected API.
    $token = $response->json('token');
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id);
});

it('rejects codes GIAM refuses with 401', function () {
    giamSsoMakeUser();
    giamFakeTokenExchange(401, ['message' => 'invalid code']);

    $this->postJson('/api/v1/sso/exchange', ['code' => 'bad-code'])->assertStatus(401);
});

it('rejects GIAM users with no Onboarding account with 403', function () {
    giamFakeTokenExchange(200, ['user' => ['giam_user_id' => 999]]);

    $this->postJson('/api/v1/sso/exchange', ['code' => 'valid-code'])->assertStatus(403);
});

it('rejects deactivated accounts and role-less accounts with 403', function () {
    giamSsoMakeUser(['can_login' => false]);
    giamFakeTokenExchange(200, ['user' => ['giam_user_id' => 601]]);
    $this->postJson('/api/v1/sso/exchange', ['code' => 'valid-code'])->assertStatus(403);

    $roleLess = giamSsoMakeUser([
        'username' => 'sso.norole', 'email' => 'sso.norole@cdp.lk', 'giam_user_id' => 602,
    ]);
    $roleLess->syncRoles([]);
    giamFakeTokenExchange(200, ['user' => ['giam_user_id' => 602]]);
    $this->postJson('/api/v1/sso/exchange', ['code' => 'valid-code'])->assertStatus(403);
});

it('returns 502 when GIAM is unreachable', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('connection refused');
    });

    $this->postJson('/api/v1/sso/exchange', ['code' => 'valid-code'])->assertStatus(502);
});

it('validates that a code is present', function () {
    $this->postJson('/api/v1/sso/exchange', [])->assertStatus(422);
});
