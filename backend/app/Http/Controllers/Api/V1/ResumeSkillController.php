<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ParseStatus;
use App\Enums\SkillSource;
use App\Http\Controllers\Controller;
use App\Http\Resources\CandidateSkillResource;
use App\Models\CandidateSkill;
use App\Models\Resume;
use App\Models\Skill;
use App\Services\Skills\SkillResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The candidate reviews what was read from their resume: they can leave a found skill
 * out of matching (stored as hidden_at; the UI calls it "Leave out") and add skills the reader missed.
 * Added skills have no quote from the resume, so matching counts them as listed only.
 */
class ResumeSkillController extends Controller
{
    private const MAX_ADDED = 50;

    public function store(Request $request, Resume $resume, SkillResolver $resolver): JsonResponse
    {
        Gate::authorize('update', $resume);
        $this->ensureParsed($resume);

        $validated = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $input = SkillResolver::normalize($validated['name']);
        if ($input === '') {
            throw ValidationException::withMessages(['name' => 'Enter a skill name.']);
        }
        $match = $resolver->resolveMany([$input])[SkillResolver::key($input)];

        $existing = $resume->skills()->where('name', $match['name'])->first();
        if ($existing && $existing->hidden_at !== null) {
            // Adding back a skill they had marked "not right" restores it, with its evidence.
            $existing->hidden_at = null;
            $existing->save();

            return (new CandidateSkillResource($existing))->response()->setStatusCode(200);
        }
        if ($existing) {
            throw ValidationException::withMessages(['name' => "{$match['name']} is already in your list."]);
        }
        if ($resume->skills()->where('source', SkillSource::Candidate->value)->count() >= self::MAX_ADDED) {
            throw ValidationException::withMessages(['name' => 'You can add up to '.self::MAX_ADDED.' skills to one resume.']);
        }

        $skill = $resume->skills()->create([
            'skill_id' => $match['skill_id'],
            'name' => $match['name'],
            'category' => $match['skill_id'] ? Skill::whereKey($match['skill_id'])->value('category') : null,
            'source' => SkillSource::Candidate,
            'strength' => null,
            'mentions' => 0,
            'evidence' => [],
        ]);

        return (new CandidateSkillResource($skill))->response()->setStatusCode(201);
    }

    /** Mark a found skill "not right" (hidden: true), or undo that. */
    public function update(Request $request, Resume $resume, CandidateSkill $skill): CandidateSkillResource
    {
        Gate::authorize('update', $resume);
        $validated = $request->validate(['hidden' => ['required', 'boolean']]);

        if ($skill->source === SkillSource::Candidate) {
            throw ValidationException::withMessages(['hidden' => 'Remove a skill you added instead of hiding it.']);
        }

        $skill->hidden_at = $validated['hidden'] ? ($skill->hidden_at ?? now()) : null;
        $skill->save();

        return new CandidateSkillResource($skill);
    }

    /** Put every skill the candidate left out back into matching, in one step. */
    public function restoreAll(Resume $resume): JsonResponse
    {
        Gate::authorize('update', $resume);

        $restored = $resume->skills()->whereNotNull('hidden_at')->update(['hidden_at' => null, 'updated_at' => now()]);

        return response()->json(['restored' => $restored]);
    }

    /** Remove a skill the candidate added. Found skills are hidden instead, so the evidence isn't lost. */
    public function destroy(Resume $resume, CandidateSkill $skill): Response
    {
        Gate::authorize('update', $resume);

        if ($skill->source !== SkillSource::Candidate) {
            throw ValidationException::withMessages(['skill' => 'Leave a skill found in your resume out of matching instead.']);
        }
        $skill->delete();

        return response()->noContent();
    }

    private function ensureParsed(Resume $resume): void
    {
        if ($resume->parse_status !== ParseStatus::Parsed) {
            throw ValidationException::withMessages(['resume' => 'Wait until this resume has been read before changing its skills.']);
        }
    }
}
