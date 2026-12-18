<?php

namespace App\Http\Controllers\Giam;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OnboardingIntegrationController extends Controller
{
    // GET /api/giam/integration/access-definition  (GIAM imports roles from here)
    public function accessDefinition(): JsonResponse
    {
        $item = fn ($m) => ['id' => (string) $m->id, 'code' => Str::slug($m->name), 'name' => $m->name, 'description' => $m->name];

        return response()->json([
            'roles' => Role::where('guard_name', 'api')->get()->map($item),
            'permissions' => Permission::where('guard_name', 'api')->get()->map($item),
            'permission_groups' => [],
            'modules' => [],
        ]);
    }

    // GET|POST /api/giam/integration/health-check
    public function health(): JsonResponse
    {
        return response()->json(['status' => 'healthy', 'project' => 'ONBOARDING']);
    }

    // POST /api/giam/integration/users  and  PUT /api/giam/integration/users/{giamUserId}
    public function upsert(Request $request, ?string $giamUserId = null): JsonResponse
    {
        $request->validate([
            'username' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'name' => 'nullable|string|max:255',
            'employee_code' => 'nullable|string|max:50',
            'roles' => 'nullable|array',
            'roles.*' => 'string',
        ]);
        $id = $giamUserId ?? $request->input('giam_user_id');
        abort_unless($id, 422, 'giam_user_id is required.');

        $user = User::where('giam_user_id', $id)->first();

        // A *different* local user already owning this username/email is a
        // 409 for both new and existing GIAM users (avoids a DB unique 500).
        $taken = User::query()
            ->when($user, fn ($q) => $q->whereKeyNot($user->id))
            ->where(function ($q) use ($request) {
                $q->where('username', $request->input('username'));
                if ($request->input('email')) {
                    $q->orWhere('email', $request->input('email'));
                }
            })
            ->exists();
        abort_if($taken, 409, 'A local user already has this username or email.');

        $employeeCode = $request->has('employee_code')
            ? ($request->input('employee_code') ?: null)
            : $user?->employee_code;

        $attributes = [
            'giam_user_id' => $id,
            'employee_code' => $employeeCode,
            // Onboarding users are employee-linked: resolve employee_id from
            // employee_code so branch/zone/hierarchy accessors keep working.
            // Unknown/absent code preserves any existing link on update.
            'employee_id' => $this->resolveEmployeeId($employeeCode, $user?->employee_id),
            'identity_source' => 'giam',
            'name' => $request->input('name') ?: $request->input('username'),
            'username' => $request->input('username'),
            'email' => $request->input('email'),
        ];

        if ($user) {
            $user->update($attributes);
        } else {
            $user = User::create($attributes + [
                'password' => Str::random(40), // unusable; sign-in is through GIAM
                'user_type' => 'staff',
                'is_active' => true,
                'can_login' => true,
            ]);
        }

        if ($request->has('roles')) {
            $this->syncRoles($user, (array) $request->input('roles'));
        }

        return response()->json(['status' => 'success', 'data' => ['id' => $user->id, 'giam_user_id' => $user->giam_user_id]]);
    }

    // PATCH /api/giam/integration/users/{giamUserId}/access
    public function access(Request $request, string $giamUserId): JsonResponse
    {
        $user = $this->findUser($giamUserId);
        $this->syncRoles($user, (array) $request->input('roles', []));
        $user->update(['is_active' => true, 'can_login' => true]);

        return response()->json(['status' => 'success', 'roles' => $user->getRoleNames()]);
    }

    // DELETE /api/giam/integration/users/{giamUserId}  and  .../{giamUserId}/access
    public function revoke(string $giamUserId): JsonResponse
    {
        $user = $this->findUser($giamUserId);
        $user->syncRoles([]);
        $user->update(['can_login' => false]);

        return response()->json(['status' => 'success']);
    }

    // POST /api/giam/integration/users/{giamUserId}/status
    public function status(Request $request, string $giamUserId): JsonResponse
    {
        // Only touch flags GIAM actually sent; absent flags stay as they are.
        $updates = [];
        if ($request->has('is_active')) {
            $updates['is_active'] = $request->boolean('is_active');
        }
        if ($request->has('can_login')) {
            $updates['can_login'] = $request->boolean('can_login');
        }

        if ($updates !== []) {
            $this->findUser($giamUserId)->update($updates);
        } else {
            $this->findUser($giamUserId);
        }

        return response()->json(['status' => 'success']);
    }

    // PUT /api/giam/integration/users/{giamUserId}/credential
    // Only called when GIAM password sync is enabled for the project. Receives a bcrypt hash, never a plain password.
    public function credential(Request $request, string $giamUserId): JsonResponse
    {
        $hash = (string) $request->input('password_verifier');
        abort_unless(preg_match('/^\$2[ayb]\$\d{2}\$[A-Za-z0-9.\/]{53}$/', $hash), 422, 'password_verifier must be a bcrypt hash.');

        $user = $this->findUser($giamUserId);
        $user->password = $hash; // already hashed: the 'hashed' cast keeps it as is
        $user->save();

        return response()->json(['status' => 'success']);
    }

    private function findUser(string $giamUserId): User
    {
        return User::where('giam_user_id', $giamUserId)->firstOr(fn () => abort(404, 'User not found.'));
    }

    private function resolveEmployeeId(?string $employeeCode, ?int $currentEmployeeId): ?int
    {
        if ($employeeCode) {
            return Employee::where('employee_code', $employeeCode)->value('id') ?? $currentEmployeeId;
        }

        return $currentEmployeeId;
    }

    /**
     * GIAM sends Spatie role IDs (from access-definition). Role names are
     * also accepted for robustness. Unknown values abort with 422.
     *
     * @param  array<int, string|int>  $roleIds
     */
    private function syncRoles(User $user, array $roleIds): void
    {
        $requested = collect($roleIds)
            ->map(fn ($r) => trim((string) $r))
            ->filter(fn ($r) => $r !== '')
            ->unique()
            ->values();

        if ($requested->isEmpty()) {
            $user->syncRoles([]);

            return;
        }

        $numeric = $requested->filter(fn ($r) => is_numeric($r))->values();
        $named = $requested->reject(fn ($r) => is_numeric($r))->values();

        $roles = Role::where('guard_name', 'api')
            ->where(function ($q) use ($numeric, $named) {
                if ($numeric->isNotEmpty()) {
                    $q->orWhereIn('id', $numeric->all());
                }
                if ($named->isNotEmpty()) {
                    $q->orWhereIn('name', $named->all());
                }
            })
            ->get();

        abort_if($roles->count() !== $requested->count(), 422, 'Unknown role in request.');

        $user->syncRoles($roles);
    }
}
