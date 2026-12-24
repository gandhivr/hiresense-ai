<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Path on the private "local" disk (storage/app/private). Never a public URL.
            $table->string('storage_key');
            $table->string('original_filename', 200);
            $table->string('mime_type', 100);
            $table->unsignedInteger('file_size');
            $table->unsignedSmallInteger('page_count')->nullable();
            $table->string('parse_status', 20)->default('pending'); // pending | parsing | parsed | failed
            $table->string('parse_error')->nullable();
            $table->timestamp('parsed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        // Filled by the AI service in Phase 4 (parse-resume).
        Schema::create('resume_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resume_id')->constrained()->cascadeOnDelete();
            $table->string('section_type', 30); // summary | experience | education | skills | projects | certifications | other
            $table->longText('extracted_text');
            $table->unsignedSmallInteger('page_reference')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resume_sections');
        Schema::dropIfExists('resumes');
    }
};
