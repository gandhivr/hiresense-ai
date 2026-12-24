<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Skill extends Model
{
    protected $fillable = ['canonical_name', 'category'];

    public function aliases(): HasMany
    {
        return $this->hasMany(SkillAlias::class);
    }
}
