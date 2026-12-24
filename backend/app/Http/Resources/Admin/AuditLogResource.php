<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\AuditLog */
class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action->value,
            'action_label' => $this->action->label(),
            'area' => $this->action->area(),
            // Null for a failed sign-in or a background job. If the account was deleted, the role remains.
            'actor' => $this->user_id
                ? ['id' => $this->user_id, 'name' => $this->actor?->name, 'role' => $this->actor_role]
                : null,
            'actor_role' => $this->actor_role,
            'subject' => $this->subject_type
                ? ['type' => $this->subject_type, 'id' => $this->subject_id, 'name' => $this->subject_name ?? null]
                : null,
            'properties' => (object) ($this->properties ?? []),
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
