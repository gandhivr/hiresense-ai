<?php

namespace App\Services\Skills;

use App\Models\Skill;
use App\Models\SkillAlias;
use Illuminate\Support\Collection;

/**
 * Maps user-entered skill names ("JS", "postgres") to canonical taxonomy skills.
 * Unknown skills are kept as typed, with skill_id = null, so nothing a recruiter enters is lost.
 */
class SkillResolver
{
    public static function normalize(string $input): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $input));
    }

    public static function key(string $input): string
    {
        return mb_strtolower(self::normalize($input));
    }

    /**
     * @param  list<string>  $inputs
     * @return array<string, array{name: string, skill_id: int|null}> keyed by self::key(input)
     */
    public function resolveMany(array $inputs): array
    {
        $normalized = collect($inputs)
            ->map(fn ($i) => self::normalize((string) $i))
            ->filter()
            ->unique(fn ($v) => mb_strtolower($v))
            ->values();

        if ($normalized->isEmpty()) {
            return [];
        }

        // The column collation is case-insensitive, so IN ('JS') also matches 'js'.
        $hits = SkillAlias::with('skill:id,canonical_name')
            ->whereIn('alias', $normalized->all())
            ->get()
            ->keyBy(fn (SkillAlias $a) => mb_strtolower($a->alias));

        $resolved = [];
        foreach ($normalized as $name) {
            $hit = $hits->get(mb_strtolower($name));
            $resolved[mb_strtolower($name)] = $hit
                ? ['name' => $hit->skill->canonical_name, 'skill_id' => $hit->skill_id]
                : ['name' => $name, 'skill_id' => null];
        }

        return $resolved;
    }

    /** Autocomplete suggestions: names/aliases starting with $query first, then names containing it. */
    public function suggest(string $query, int $limit = 10): Collection
    {
        $q = self::normalize($query);
        if ($q === '') {
            return collect();
        }
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q);

        return Skill::query()
            ->where(function ($w) use ($like) {
                $w->where('canonical_name', 'like', $like.'%')
                    ->orWhere('canonical_name', 'like', '%'.$like.'%')
                    ->orWhereHas('aliases', fn ($a) => $a->where('alias', 'like', $like.'%'));
            })
            ->orderByRaw('canonical_name LIKE ? DESC', [$like.'%'])
            ->orderByRaw('CHAR_LENGTH(canonical_name)')
            ->limit($limit)
            ->get(['id', 'canonical_name', 'category']);
    }
}
