<?php

namespace App\Http\Resources;

use App\Domain\Rule\Rule;
use Illuminate\Http\Resources\Json\JsonResource;

final class RuleResource extends JsonResource
{
    public function __construct(Rule $rule)
    {
        parent::__construct($rule);
    }

    public function toArray($request): array
    {
        /** @var Rule $r */
        $r = $this->resource;
        return [
            'id'              => $r->id->uuid,
            'group_id'        => $r->groupId->uuid,
            'source'          => $r->source,
            'type'            => $r->type->value,
            'priority'        => $r->priority,
            'status'          => $r->status->value,
            'params'          => $r->params,
            'effective_from'  => $r->effectiveFrom?->toIso8601String(),
            'effective_until' => $r->effectiveUntil?->toIso8601String(),
            'superseded_at'   => $r->supersededAt?->toIso8601String(),
            'paused_by'       => $r->pausedBy,
            'pause_reason'    => $r->pauseReason,
            'paused_until'    => $r->pausedUntil?->toIso8601String(),
            'created_at'      => $r->createdAt->toIso8601String(),
            'updated_at'      => $r->updatedAt->toIso8601String(),
        ];
    }
}
