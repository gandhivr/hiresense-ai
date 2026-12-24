<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One practice question in a saved set. The candidate can tick it off as practised. */
class InterviewQuestion extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'strong_answer' => 'array',
            'practiced_at' => 'datetime',
            'position' => 'integer',
        ];
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(AiGeneration::class, 'ai_generation_id');
    }
}
