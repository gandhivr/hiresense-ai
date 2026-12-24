<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Confirming an email address. The link (VerifyEmailNotification) opens the React app, which
 * sends its signed parameters here. It works signed in or not, in any browser: the signature
 * proves HireSense made the link, and the hash ties it to the address it was sent to.
 */
class EmailVerificationController extends Controller
{
    public const BAD_LINK = 'This confirmation link isn’t valid any more. Ask for a new one from your account page.';

    /** Route middleware `signed:relative` has already checked the signature and expiry. */
    public function verify(string $id, string $hash): JsonResponse
    {
        $user = User::find($id);

        // An address changed since the link was sent fails here, so old links can't confirm it.
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403, self::BAD_LINK);
        }

        $already = $user->hasVerifiedEmail();
        if (! $already) {
            $user->markEmailAsVerified();
            event(new Verified($user));
            Audit::record(AuditAction::EmailVerified, $user, actor: $user);
        }

        return response()->json([
            'message' => $already ? 'This email address was already confirmed.' : 'Thanks! Your email address is confirmed.',
            'data' => ['already_confirmed' => $already],
        ]);
    }

    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email address is already confirmed.']);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => "We’ve sent a new confirmation link to {$user->email}."]);
    }
}
