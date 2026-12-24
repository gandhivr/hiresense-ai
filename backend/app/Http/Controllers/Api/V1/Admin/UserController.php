<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Accounts, for the admin: find one, and suspend or reactivate it. Nothing else about a person. */
class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(Role::class)],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
        ]);

        $users = User::query()
            ->with('organizations:id,name')
            ->withMax('auditLogs as last_seen_at', 'created_at')
            ->when($validated['q'] ?? null, function ($query, string $q) {
                $like = '%'.addcslashes($q, '\\%_').'%';
                $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->when($validated['role'] ?? null, fn ($q, $role) => $q->where('role', $role))
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return AdminUserResource::collection($users);
    }

    public function update(Request $request, User $user): AdminUserResource
    {
        $validated = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);

        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['status' => 'You can’t suspend your own account.']);
        }
        if ($user->isAdmin()) {
            throw ValidationException::withMessages(['status' => 'Admin accounts can’t be suspended here.']);
        }

        if ($user->status !== $validated['status']) {
            $user->status = $validated['status'];
            // Their sessions are left for EnsureActiveAccount: it ends each one on its next request
            // and says why, which deleting the session rows here would hide (a plain 401 instead).
            // Every signed-in route runs it; tests/Feature/Hardening/SuspensionCoverageTest checks that.
            $user->save();

            Audit::record(
                $user->status === 'suspended' ? AuditAction::UserSuspended : AuditAction::UserReactivated,
                $user,
                ['role' => $user->role->value],
            );
        }

        return new AdminUserResource($user->load('organizations:id,name')->loadMax('auditLogs as last_seen_at', 'created_at'));
    }
}
