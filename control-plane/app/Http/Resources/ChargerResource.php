<?php

namespace App\Http\Resources;

use App\Domain\Charger\Charger;
use Illuminate\Http\Resources\Json\JsonResource;

final class ChargerResource extends JsonResource
{
    public function __construct(Charger $charger)
    {
        parent::__construct($charger);
    }

    public function toArray($request): array
    {
        /** @var Charger $c */
        $c = $this->resource;
        return [
            'id'                     => $c->id->uuid,
            'group_id'               => $c->groupId->uuid,
            'name'                   => $c->name,
            'external_id'            => $c->externalId,
            'hardware_max_amperes'   => $c->hardwareMax->value,
            'confirmation_required'  => $c->confirmationRequired,
            'created_at'             => $c->createdAt->toIso8601String(),
            'updated_at'             => $c->updatedAt->toIso8601String(),
        ];
    }
}
