<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs an account out on other devices, after its password changes or it is deleted.
 *
 * Two things keep a browser signed in: its session, and a "remember me" cookie. A new remember
 * token makes every such cookie useless. Sessions are rows in the sessions table when
 * SESSION_DRIVER=database (the default here and in Docker); other drivers keep them where this
 * can't reach, and those sessions simply run out after SESSION_LIFETIME.
 */
final class Sessions
{
    /** Ends every session of the account except $keepSessionId, and every remember-me cookie. */
    public static function endOthers(User $user, ?string $keepSessionId = null): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        self::deleteRows($user->getKey(), $keepSessionId);
    }

    /** Ends all of them, this browser's included. */
    public static function endAll(User $user): void
    {
        self::endOthers($user);
    }

    /** Removes the account's stored sessions, for example once the account itself is gone. */
    public static function deleteRows(int $userId, ?string $keepSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();
    }
}
