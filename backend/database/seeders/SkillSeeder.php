<?php

namespace Database\Seeders;

use App\Models\Skill;
use App\Models\SkillAlias;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Loads the shared taxonomy (ai-service/data/skills.json). Safe to re-run: skills are
 * upserted by name and all aliases are rebuilt from the file.
 */
class SkillSeeder extends Seeder
{
    public function run(): void
    {
        $path = config('hiresense.skills_taxonomy');
        if (! is_file($path)) {
            throw new RuntimeException("Skill taxonomy not found at {$path}");
        }

        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            SkillAlias::query()->delete();

            foreach ($data['skills'] as $entry) {
                $skill = Skill::updateOrCreate(
                    ['canonical_name' => $entry['name']],
                    ['category' => $entry['category']],
                );

                $exact = $entry['exact'] ?? [];
                $forms = []; // lowercase => [alias, is_exact]
                if (! in_array($entry['name'], $exact, true)) {
                    $forms[mb_strtolower($entry['name'])] = [$entry['name'], false];
                }
                foreach ($entry['aliases'] as $alias) {
                    $forms[mb_strtolower($alias)] ??= [$alias, false];
                }
                foreach ($exact as $form) {
                    $forms[mb_strtolower($form)] = [$form, true];
                }

                $now = now();
                SkillAlias::insert(array_map(fn ($f) => [
                    'skill_id' => $skill->id,
                    'alias' => $f[0],
                    'is_exact' => $f[1],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], array_values($forms)));
            }
        });

        $this->command?->info(sprintf('Skill taxonomy %s: %d skills loaded.', $data['version'], count($data['skills'])));
    }
}
