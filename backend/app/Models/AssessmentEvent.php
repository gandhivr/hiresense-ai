<?php

namespace App\Models;

use App\Enums\MonitoringEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something the test page noticed during a monitored attempt. Written only by code. */
class AssessmentEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'type' => MonitoringEvent::class,
            'position' => 'integer',
            'seconds' => 'integer',
            'characters' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AssessmentAttempt::class, 'assessment_attempt_id');
    }
}
