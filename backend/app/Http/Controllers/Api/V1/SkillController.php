<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Skill;
use App\Services\Skills\SkillResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Skill autocomplete for job forms. */
class SkillController extends Controller
{
    public function index(Request $request, SkillResolver $resolver): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'min:1', 'max:60']]);

        $skills = $resolver->suggest($validated['q'])->map(fn (Skill $s) => [
            'id' => $s->id,
            'name' => $s->canonical_name,
            'category' => $s->category,
        ]);

        return response()->json(['data' => $skills]);
    }
}
