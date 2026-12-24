<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skill taxonomy, seeded from ai-service/data/skills.json (see SkillSeeder).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('canonical_name', 100)->unique();
            $table->string('category', 30)->index();
            $table->timestamps();
        });

        Schema::create('skill_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('skill_id')->constrained()->cascadeOnDelete();
            // utf8mb4_unicode_ci collation makes this unique + lookups case-insensitive.
            $table->string('alias', 100)->unique();
            // True for forms that only count with exact capitalisation in free text (e.g. "Go").
            $table->boolean('is_exact')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skill_aliases');
        Schema::dropIfExists('skills');
    }
};
