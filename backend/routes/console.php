<?php

use App\Models\AuditLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run with `php artisan schedule:work` (the `scheduler` service in Docker).
// Deletes activity-log entries older than hiresense.audit.retention_days.
Schedule::command('model:prune', ['--model' => [AuditLog::class]])->daily();

// Submits assessments whose time ran out while nobody had them open (Phase 10).
Schedule::command('hiresense:close-assessments')->everyMinute()->withoutOverlapping();
