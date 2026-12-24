<?php

namespace App\Actions\Applications;

use App\Enums\ApplicationStage;
use App\Enums\AuditAction;
use App\Models\Application;
use App\Models\ApplicationNote;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the hiring team does with an application: move it to another stage and write internal
 * notes. Every change is made by a person and recorded with who made it; nothing moves by
 * itself. The caller has already checked that the user may review this application.
 */
final class ReviewApplication
{
    /** Moves the application (if it isn't there already) and adds the optional note in the same transaction. */
    public function moveStage(Application $application, ApplicationStage $to, string $note, User $actor): void
    {
        $note = trim($note);
        $from = null;

        DB::transaction(function () use ($application, $to, $note, $actor, &$from) {
            $current = Application::whereKey($application->id)->lockForUpdate()->firstOrFail();
            if ($current->stage === ApplicationStage::Withdrawn) {
                throw ValidationException::withMessages(['stage' => 'The candidate withdrew this application, so its stage can’t change.']);
            }
            if ($current->stage !== $to) {
                $from = $current->stage; // set only when the stage really changes
                $current->forceFill(['stage' => $to, 'stage_changed_at' => now()])->save();
                $current->recordStage($from, $to, $actor);
            }
            if ($note !== '') {
                $this->createNote($current, $note, $actor);
            }
        });

        if ($from !== null) {
            Audit::record(AuditAction::ApplicationStageChanged, $application, ['from' => $from->value, 'to' => $to->value], $actor);
        }
        if ($note !== '') {
            Audit::record(AuditAction::ApplicationNoteAdded, $application, ['length' => mb_strlen($note)], $actor);
        }
    }

    public function addNote(Application $application, string $body, User $actor): ApplicationNote
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a note first.']);
        }

        $note = $this->createNote($application, $body, $actor);
        Audit::record(AuditAction::ApplicationNoteAdded, $application, ['length' => mb_strlen($body)], $actor); // the length, never the text

        return $note;
    }

    private function createNote(Application $application, string $body, User $actor): ApplicationNote
    {
        $note = new ApplicationNote(['body' => $body]);
        $note->application_id = $application->id;
        $note->author_id = $actor->id;
        $note->save();

        return $note;
    }
}
