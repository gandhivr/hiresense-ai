<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named job_postings (not "jobs") because Laravel's queue already owns the `jobs` table.
 * A row is either a recruiter's posting (organization_id set) or a candidate's private
 * "job target" pasted from elsewhere (organization_id null, status = private).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description');
            $table->string('location_type', 20)->nullable(); // onsite | remote | hybrid
            $table->string('location', 120)->nullable();
            $table->unsignedTinyInteger('experience_min_years')->nullable();
            $table->string('status', 20)->default('draft'); // draft | published | closed | private
            $table->timestamp('published_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'published_at']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('job_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            // Null when the entered skill is not in the taxonomy yet; raw_text keeps what was typed
            // (or the canonical name when it was recognised).
            $table->foreignId('skill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('raw_text', 100);
            $table->string('requirement_type', 20); // required | preferred
            $table->timestamps();

            $table->unique(['job_posting_id', 'raw_text']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_requirements');
        Schema::dropIfExists('job_postings');
    }
};
