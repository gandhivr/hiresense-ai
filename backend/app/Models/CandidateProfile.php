<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateProfile extends Model
{
    protected $fillable = ['headline', 'location', 'summary'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
