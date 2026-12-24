<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResumeSection extends Model
{
    protected $fillable = ['section_type', 'heading', 'extracted_text', 'page_reference', 'position'];

    public function resume(): BelongsTo
    {
        return $this->belongsTo(Resume::class);
    }
}
