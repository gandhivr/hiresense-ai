<?php

namespace App\Jobs;

use App\Enums\ParseStatus;
use App\Enums\SkillSource;
use App\Models\CandidateSkill;
use App\Models\Resume;
use App\Models\ResumeSection;
use App\Models\Skill;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiRequestRejected;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a resume PDF to the AI service and stores what it read: sections, skills with
 * evidence, education level. Runs on the queue after every upload or replace.
 *
 * The job carries the storage key it was queued for. If the file is replaced or deleted
 * meanwhile, the job's result belongs to a file that no longer exists and is thrown away.
 */
class ParseResume implements ShouldQueue
{
    use Queueable;

    /** Service outages are retried with backoff; a refused file (scanned, too long…) is not. */
    public int $tries = 3;

    public int $timeout = 60;

    public const UNAVAILABLE_MESSAGE = 'We couldn’t read this resume because the reading service isn’t responding. Try again in a few minutes.';

    private const LEVELS = ['diploma', 'bachelor', 'master', 'phd'];

    public function __construct(public int $resumeId, public string $storageKey) {}

    /** @return list<int> seconds before the 2nd and 3rd attempts */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(AiClient $ai): void
    {
        if (! $this->current()->exists()) {
            return; // replaced or deleted since this job was queued
        }
        $this->current()->update(['parse_status' => ParseStatus::Parsing->value, 'parse_error' => null]);

        $disk = Storage::disk(config('hiresense.resumes.disk'));
        if (! $disk->exists($this->storageKey)) {
            $this->markFailed('The file is no longer available. Upload it again.');

            return;
        }

        try {
            $result = $ai->parseResume((string) $disk->get($this->storageKey), (string) Str::uuid());
        } catch (AiRequestRejected $e) {
            $this->markFailed($e->getMessage());

            return;
        }
        // AiServiceUnavailable is not caught: the queue retries, then failed() explains.

        $this->store($result);
    }

    /** Called by the queue once all attempts are used up. */
    public function failed(?Throwable $e): void
    {
        $this->markFailed(self::UNAVAILABLE_MESSAGE);
    }

    /** The resume row, only while it still holds the file this job was queued for. */
    private function current()
    {
        return Resume::whereKey($this->resumeId)->where('storage_key', $this->storageKey);
    }

    private function markFailed(string $message): void
    {
        $this->current()->update([
            'parse_status' => ParseStatus::Failed->value,
            'parse_error' => Str::limit($message, 250),
        ]);
    }

    /** @param array<string, mixed> $result ParseResumeResponse */
    private function store(array $result): void
    {
        $sections = array_slice(array_filter((array) ($result['sections'] ?? []), 'is_array'), 0, 60);
        $skills = array_slice(array_filter((array) ($result['skills'] ?? []), 'is_array'), 0, 500);
        $skillIds = $this->skillIds(array_column($skills, 'name'));

        DB::transaction(function () use ($result, $sections, $skills, $skillIds) {
            $resume = Resume::whereKey($this->resumeId)->lockForUpdate()->first();
            if (! $resume || $resume->storage_key !== $this->storageKey) {
                return;
            }

            // Re-reading the same file keeps the candidate's corrections: hidden skills stay hidden,
            // and skills they added stay unless the reader now finds them itself (with evidence).
            $extracted = CandidateSkill::where('resume_id', $resume->id)->where('source', SkillSource::Extracted->value);
            $hidden = array_map('mb_strtolower', (clone $extracted)->whereNotNull('hidden_at')->pluck('name')->all());
            $extracted->delete();
            $added = CandidateSkill::where('resume_id', $resume->id)->get()->keyBy(fn ($s) => mb_strtolower($s->name));

            ResumeSection::where('resume_id', $resume->id)->delete();
            foreach (array_values($sections) as $i => $s) {
                $resume->sections()->create([
                    'section_type' => Str::limit((string) ($s['type'] ?? 'other'), 30, ''),
                    'heading' => isset($s['heading']) ? Str::limit((string) $s['heading'], 120, '') : null,
                    'extracted_text' => (string) ($s['text'] ?? ''),
                    'page_reference' => is_int($s['page'] ?? null) ? $s['page'] : null,
                    'position' => $i,
                ]);
            }

            $seen = [];
            foreach ($skills as $s) {
                $name = Str::limit(trim((string) ($s['name'] ?? '')), 100, '');
                $key = mb_strtolower($name);
                if ($name === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $added->get($key)?->delete();

                $skill = new CandidateSkill([
                    'skill_id' => $skillIds[$key] ?? null,
                    'name' => $name,
                    'category' => isset($s['category']) ? Str::limit((string) $s['category'], 30, '') : null,
                    'source' => SkillSource::Extracted,
                    'strength' => ($s['strength'] ?? null) === 'strong' ? 'strong' : 'weak',
                    'mentions' => max(0, min(65535, (int) ($s['mentions'] ?? 1))),
                    'evidence' => self::evidence($s['evidence'] ?? []),
                ]);
                $skill->hidden_at = in_array($key, $hidden, true) ? now() : null;
                $resume->skills()->save($skill);
            }

            $education = (array) ($result['education'] ?? []);
            $level = $education['highest_level'] ?? null;
            $resume->forceFill([
                'parse_status' => ParseStatus::Parsed,
                'parse_error' => null,
                'page_count' => is_int($result['page_count'] ?? null) ? $result['page_count'] : null,
                'parser_version' => Str::limit((string) ($result['parser_version'] ?? ''), 20, '') ?: null,
                'taxonomy_version' => Str::limit((string) ($result['taxonomy_version'] ?? ''), 20, '') ?: null,
                'education_level' => in_array($level, self::LEVELS, true) ? $level : null,
                'certifications' => self::strings($education['certifications'] ?? [], 30, 200),
                'parse_warnings' => self::strings($result['warnings'] ?? [], 10, 60),
                'parsed_at' => now(),
            ])->save();
        });
    }

    /**
     * @param  list<mixed>  $names
     * @return array<string, int> lower-case canonical name => skills.id
     */
    private function skillIds(array $names): array
    {
        $names = array_values(array_filter(array_map(fn ($n) => is_string($n) ? trim($n) : '', $names)));
        if ($names === []) {
            return [];
        }

        return Skill::whereIn('canonical_name', $names)->pluck('id', 'canonical_name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])
            ->all();
    }

    /** @return list<array{text: string, section: string, page: int|null}> */
    public static function evidence(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($e) => is_array($e) && is_string($e['text'] ?? null) && trim($e['text']) !== '')
            ->take(3)
            ->map(fn ($e) => [
                'text' => Str::limit($e['text'], 1000, ''),
                'section' => Str::limit((string) ($e['section'] ?? 'other'), 30, ''),
                'page' => is_int($e['page'] ?? null) ? $e['page'] : null,
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private static function strings(mixed $items, int $max, int $length): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->take($max)
            ->map(fn ($v) => Str::limit(trim($v), $length, ''))
            ->values()
            ->all();
    }
}
