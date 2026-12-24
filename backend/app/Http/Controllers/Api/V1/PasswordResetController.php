<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Sessions;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot your password?": an email with a link (ResetPasswordNotification), then a new password.
 * Neither step tells a visitor whether an account uses an address.
 */
class PasswordResetController extends Controller
{
    public const LINK_SENT = 'If an account uses that address, we’ve sent it a link to choose a new password. Check your inbox, and your spam folder too.';

    public const BAD_LINK = 'This link has expired or has already been used. Ask for a new one.';

    public function sendLink(ForgotPasswordRequest $request): JsonResponse
    {
        $email = Str::lower($request->validated('email'));
        $user = User::where('email', $email)->first();

        if ($user) {
            // Laravel refuses a second link to one account within a minute (auth.passwords.*.throttle).
            $status = Password::broker()->sendResetLink(['email' => $email]);
            Audit::record(AuditAction::PasswordResetRequested, $user,
                $status === PasswordBroker::RESET_THROTTLED ? ['reason' => 'throttled'] : []);
        }

        // The same answer either way, so the form can't be used to find out who has an account.
        return response()->json(['message' => self::LINK_SENT]);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $changed = null;

        $status = Password::broker()->reset(
            ['email' => Str::lower($data['email']), 'password' => $data['password'], 'token' => $data['token']],
            function (User $user, string $password) use (&$changed) {
                $user->forceFill(['password' => $password]);
                // Only someone who can read the inbox has the link, so the address is theirs.
                if (! $user->hasVerifiedEmail()) {
                    $user->forceFill(['email_verified_at' => now()]);
                }
                Sessions::endAll($user); // saves, and signs out every device
                event(new PasswordReset($user));
                $changed = $user;
            },
        );

        if ($status !== PasswordBroker::PASSWORD_RESET || ! $changed) {
            // A wrong address and a wrong token look the same from outside.
            throw ValidationException::withMessages(['token' => self::BAD_LINK]);
        }

        Audit::record(AuditAction::PasswordReset, $changed, actor: $changed);

        return response()->json(['message' => 'Your password has been changed. Sign in with your new password.']);
    }
}
