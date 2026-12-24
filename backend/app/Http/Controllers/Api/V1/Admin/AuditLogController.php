<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The activity log, newest first, with filters. Read-only: nobody can edit or delete entries. */
class AuditLogController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'action' => ['nullable', Rule::enum(AuditAction::class)],
            'area' => ['nullable', Rule::in(AuditAction::areas())],
            'user_id' => ['nullable', 'integer'],
            'subject_type' => ['nullable', 'string', 'max:40'],
            'subject_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $logs = AuditLog::query()
            ->with('actor:id,name,role')
            ->when($validated['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($validated['area'] ?? null, fn ($q, $area) => $q->where('action', 'like', $area.'.%'))
            // One person's activity: what they did, and what was done to their account.
            ->when($validated['user_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w
                ->where('user_id', $id)
                ->orWhere(fn ($s) => $s->where('subject_type', 'user')->where('subject_id', $id))))
            ->when($validated['subject_type'] ?? null, fn ($q, $type) => $q->where('subject_type', $type))
            ->when($validated['subject_id'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        // Name the accounts that entries are about (a failed sign-in, a suspension) in one query.
        $userIds = $logs->getCollection()->where('subject_type', 'user')->pluck('subject_id')->unique()->values();
        $names = $userIds->isEmpty() ? collect() : User::whereIn('id', $userIds)->pluck('name', 'id');
        $logs->getCollection()->each(fn (AuditLog $log) => $log->setAttribute(
            'subject_name',
            $log->subject_type === 'user' ? ($names[$log->subject_id] ?? null) : null,
        ));

        return AuditLogResource::collection($logs)->additional(['meta' => [
            'actions' => collect(AuditAction::cases())->map(fn (AuditAction $a) => [
                'value' => $a->value,
                'label' => $a->label(),
                'area' => $a->area(),
            ])->values(),
            'areas' => AuditAction::areas(),
            'retention_days' => (int) config('hiresense.audit.retention_days'),
        ]]);
    }
}
