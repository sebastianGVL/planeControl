<?php

namespace App\Http\Resources;

use App\Domain\Group\Group;
use Illuminate\Http\Resources\Json\JsonResource;

final class GroupResource extends JsonResource
{
    public function __construct(Group $group)
    {
        parent::__construct($group);
    }

    public function toArray($request): array
    {
        /** @var Group $g */
        $g = $this->resource;
        return [
            'id'          => $g->id->uuid,
            'name'        => $g->name,
            'max_amperes' => $g->maxAmperes->value,
            'created_at'  => $g->createdAt->toIso8601String(),
            'updated_at'  => $g->updatedAt->toIso8601String(),
        ];
    }
}
