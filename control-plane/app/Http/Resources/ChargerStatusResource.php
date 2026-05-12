<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Per-charger status row (§10.4).
 *
 * @property array{
 *   id: string,
 *   external_id: string,
 *   hardware_max_amperes: int,
 *   desired_amperes: ?int,
 *   applied_amperes: ?int,
 *   drift: bool,
 *   source_rule_id: ?string,
 *   last_error: ?string,
 *   retry_count: int,
 * } $resource
 */
final class ChargerStatusResource extends JsonResource
{
    public function toArray($request): array
    {
        return $this->resource;
    }
}
