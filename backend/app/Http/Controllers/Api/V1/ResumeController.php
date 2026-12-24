<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Resumes\StoreResume;
use App\Enums\AuditAction;
use App\Enums\ParseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Resumes\ResumeFileRequest;
use App\Http\Resources\ResumeResource;
use App\Jobs\ParseResume;
use App\Models\CandidateSkill;
use App\Models\Resume;
use App\Models\ResumeSection;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Candidate resume files. Files live on the private disk under a random name; the original
 * filename is only metadata. Every upload or replace queues ParseResume, which moves the
 * resume from pending → parsing → parsed (or failed, with a message the candidate can act on).
 */
class ResumeController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return ResumeResource::collection(
            $request->user()->resumes()->withCount(['skills' => fn ($q) => $q->visible()])->latest()->get()
        );
    }

    public function store(ResumeFileRequest $request, StoreResume $storeResume): JsonResponse
    {
        $resume = $storeResume->handle($request->user(), $request->file('file'));

        return (new ResumeResource($resume))->response()->setStatusCode(201);
    }

    /** One resume with what was read from it: sections and skills (hidden ones included, flagged). */
    public function show(Resume $resume): ResumeResource
    {
        Gate::authorize('view', $resume);

        return new ResumeResource($resume->load(['sections', 'skills']));
    }

    /** Try reading the file again, after a failure (for example while the AI service was down). */
    public function parse(Resume $resume): ResumeResource
    {
        Gate::authorize('update', $resume);

        if ($resume->parse_status === ParseStatus::Parsed) {
            throw ValidationException::withMessages(['resume' => 'This resume has already been read.']);
        }
        if ($resume->parse_status === ParseStatus::Parsing) {
            throw ValidationException::withMessages(['resume' => 'This resume is being read right now.']);
        }

        $resume->forceFill(['parse_status' => ParseStatus::Pending, 'parse_error' => null])->save();
        ParseResume::dispatch($resume->id, $resume->storage_key);

        return new ResumeResource($resume);
    }

    /** Streams the PDF inline to its owner only. */
    public function file(Resume $resume): StreamedResponse
    {
        Gate::authorize('view', $resume);
        abort_unless($this->disk()->exists($resume->storage_key), 404, 'The file is no longer available.');

        return $this->disk()->response($resume->storage_key, $resume->original_filename, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    /** Swaps the file and resets everything derived from the old one. */
    public function replace(ResumeFileRequest $request, Resume $resume): ResumeResource
    {
        Gate::authorize('update', $resume);

        $file = $request->file('file');
        $oldKey = $resume->storage_key;
        $newKey = StoreResume::storeFile($file, $resume->user_id);

        try {
            DB::transaction(function () use ($resume, $file, $newKey) {
                $resume->fill(StoreResume::metadata($file));
                $resume->storage_key = $newKey;
                $resume->parse_status = ParseStatus::Pending;
                $resume->parse_error = null;
                $resume->page_count = null;
                $resume->parsed_at = null;
                $resume->parser_version = null;
                $resume->taxonomy_version = null;
                $resume->education_level = null;
                $resume->certifications = null;
                $resume->parse_warnings = null;
                $resume->save();
                ResumeSection::where('resume_id', $resume->id)->delete();
                // A new file: corrections made to the old one no longer apply.
                CandidateSkill::where('resume_id', $resume->id)->delete();
            });
        } catch (\Throwable $e) {
            $this->disk()->delete($newKey);
            throw $e;
        }

        $this->deleteFile($oldKey);
        ParseResume::dispatch($resume->id, $newKey);
        Audit::record(AuditAction::ResumeReplaced, $resume, ['size_kb' => (int) ceil($resume->file_size / 1024)]);

        return new ResumeResource($resume->fresh());
    }

    public function destroy(Resume $resume): Response
    {
        Gate::authorize('delete', $resume);

        $key = $resume->storage_key;
        $resume->delete(); // sections cascade in the database
        $this->deleteFile($key);
        Audit::record(AuditAction::ResumeDeleted, $resume);

        return response()->noContent();
    }

    private function disk()
    {
        return Storage::disk(config('hiresense.resumes.disk'));
    }

    private function deleteFile(string $key): void
    {
        if (! $this->disk()->delete($key)) {
            // Not fatal for the user; log the key (not the content) so it can be cleaned up.
            Log::warning('Resume file could not be deleted', ['storage_key' => $key]);
        }
    }
}
