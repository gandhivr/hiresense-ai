<?php

namespace App\Actions\Resumes;

use App\Enums\AuditAction;
use App\Enums\ParseStatus;
use App\Jobs\ParseResume;
use App\Models\Resume;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Keeps a candidate's PDF on the private disk under a random name and queues ParseResume.
 * Used by the API (ResumeController) and by the demo data command.
 */
final class StoreResume
{
    public function handle(User $user, UploadedFile $file): Resume
    {
        $max = config('hiresense.resumes.max_per_user');
        if ($user->resumes()->count() >= $max) {
            throw ValidationException::withMessages([
                'file' => "You can keep up to {$max} resumes. Delete or replace one first.",
            ]);
        }

        $key = self::storeFile($file, $user->id);

        try {
            $resume = new Resume(self::metadata($file));
            $resume->user_id = $user->id;
            $resume->storage_key = $key;
            $resume->parse_status = ParseStatus::Pending;
            $resume->save();
        } catch (\Throwable $e) {
            self::disk()->delete($key); // don't leave an orphaned file behind
            throw $e;
        }

        ParseResume::dispatch($resume->id, $key);
        Audit::record(AuditAction::ResumeUploaded, $resume, ['size_kb' => (int) ceil($resume->file_size / 1024)], $user);

        return $resume;
    }

    public static function storeFile(UploadedFile $file, int $userId): string
    {
        $key = $file->storeAs("resumes/{$userId}", Str::uuid()->toString().'.pdf', ['disk' => config('hiresense.resumes.disk')]);
        if ($key === false) {
            throw new RuntimeException('Could not store the uploaded resume.');
        }

        return $key;
    }

    /** @return array{original_filename: string, mime_type: string, file_size: int} */
    public static function metadata(UploadedFile $file): array
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = Str::limit(trim($name), 190, '');

        return [
            'original_filename' => $name !== '' ? $name : 'resume.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => (int) $file->getSize(),
        ];
    }

    private static function disk()
    {
        return Storage::disk(config('hiresense.resumes.disk'));
    }
}
