<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Session (cookie) authentication for the React SPA via Laravel Sanctum.
 * The SPA first calls GET /sanctum/csrf-cookie, then these endpoints.
 */
class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
            $user->role = Role::from($data['role']);
            $user->status = 'active';
            $user->save();

            if ($user->isRecruiter()) {
                $org = Organization::create(['name' => $data['organization_name']]);
                $org->members()->attach($user->id, ['member_role' => 'owner']);
            } else {
                $user->candidateProfile()->create();
            }

            return $user;
        });

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        Audit::record(AuditAction::Registered, $user, ['role' => $user->role->value], $user);

        // Queued: "Confirm your email". Nothing waits for it; the app shows a reminder until then.
        $user->sendEmailVerificationNotification();

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request): UserResource
    {
        $credentials = $request->only('email', 'password');

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            // The log names the account only if it exists, and never stores the typed email.
            $target = User::where('email', $request->input('email'))->first();
            Audit::record(AuditAction::LoginFailed, $target, ['reason' => $target ? 'wrong_password' : 'unknown_account']);

            // Same message for unknown email and wrong password, so accounts can't be enumerated.
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if ($user->status !== 'active') {
            Auth::guard('web')->logout();
            Audit::record(AuditAction::LoginFailed, $user, ['reason' => 'suspended'], actor: null);
            throw ValidationException::withMessages(['email' => 'This account is suspended.']);
        }

        $request->session()->regenerate();
        Audit::record(AuditAction::LoggedIn, actor: $user);

        return new UserResource($user);
    }

    public function logout(Request $request): Response
    {
        if ($user = $request->user()) {
            Audit::record(AuditAction::LoggedOut, actor: $user);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
