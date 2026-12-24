<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes the activity log. Call it after the action has succeeded (outside any transaction).
 *
 * Properties must be small facts: ids, stages, counts, job titles. Never put resume text,
 * note text, file names, email addresses or anything a candidate wrote into them.
 */
final class Audit
{
    /** @param array<string, scalar|null> $properties */
    public static function record(
        AuditAction $action,
        ?Model $subject = null,
        array $properties = [],
        ?User $actor = null,
    ): void {
        $actor ??= Auth::user();
        $request = request();

        try {
            $log = new AuditLog;
            $log->forceFill([
                'user_id' => $actor?->getKey(),
                'actor_role' => $actor?->role?->value,
                'action' => $action,
                'subject_type' => $subject ? Str::snake(class_basename($subject)) : null,
                'subject_id' => $subject?->getKey(),
                'properties' => $properties ?: null,
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'created_at' => now(),
            ])->save();
        } catch (\Throwable $e) {
            // The person's action already succeeded; a missing log line must not undo it.
            Log::error('Could not write the activity log', ['action' => $action->value, 'error' => $e->getMessage()]);
        }
    }

    /**
     * For artisan commands: what they record shows the command as the device (the admin's log
     * reads "Command line"), instead of the placeholder request a console app starts with.
     */
    public static function fromCommand(string $name): void
    {
        app()->instance('request', Request::create('/', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'php artisan '.$name,
        ]));
    }
}
