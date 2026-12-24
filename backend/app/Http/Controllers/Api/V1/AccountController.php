<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Account\DeleteAccount;
use App\Actions\Account\DescribeHoldings;
use App\Actions\Account\ExportAccountData;
use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\DeleteAccountRequest;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Http\Requests\Account\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The signed-in person's own account: name, password, their data, and deleting it. */
class AccountController extends Controller
{
    /** The account and, for the "Delete account" section, what it holds. */
    public function show(Request $request, DescribeHoldings $holdings): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => [
            'user' => (new UserResource($user))->resolve($request),
            'holdings' => $holdings->for($user),
        ]]);
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();
        $user->name = $request->validated('name');
        $user->save();
        Audit::record(AuditAction::ProfileUpdated, $user);

        return new UserResource($user);
    }

    /** A new password signs the account out everywhere else; this browser stays signed in. */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['password' => $request->validated('password')]);

        $session = $request->session();
        Sessions::endOthers($user, $session->getId()); // saves the new password, new remember token

        // A remember-me cookie on this browser now holds the old token: issue a new one.
        $guard = Auth::guard('web');
        if ($request->cookies->has($guard->getRecallerName())) {
            $guard->login($user, remember: true);
        }
        // A new id for this session too, and the old one destroyed, in case it had leaked.
        $session->regenerate(destroy: true);

        Audit::record(AuditAction::PasswordChanged, $user);

        return response()->json(['message' => 'Password changed. Any other device signed in to this account has been signed out.']);
    }

    /** A zip of everything the account holds (ExportAccountData). */
    public function export(Request $request, ExportAccountData $export): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        ['path' => $path, 'filename' => $filename] = $export->handle($user);
        Audit::record(AuditAction::AccountExported, $user);

        return response()->download($path, $filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    public function destroy(DeleteAccountRequest $request, DeleteAccount $delete): Response
    {
        /** @var User $user */
        $user = $request->user();
        $role = $user->role->value;

        $delete->handle($user);

        // Not logout(): it saves a new remember token on the user, and saving a deleted model
        // inserts it again. logoutCurrentDevice() only forgets this browser's session and cookie.
        Auth::guard('web')->logoutCurrentDevice();
        // auth:sanctum made its guard the default, and it still holds the deleted user: forget it,
        // or the activity log below would name an account that no longer exists.
        Auth::forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // After signing out, so the entry names no actor: the account it would point to is gone.
        Audit::record(AuditAction::AccountDeleted, $user, ['role' => $role]);

        return response()->noContent();
    }
}
