<?php

namespace App\Domain\Resolver;

use App\Domain\Common\ChargerId;

final readonly class DesiredStateMap
{
    /** @param array<string, Allocation> $allocations keyed by ChargerId::uuid */
    public function __construct(public array $allocations) {}

    public function get(ChargerId $id): Allocation
    {
        if (!isset($this->allocations[$id->uuid])) {
            throw new \OutOfBoundsException("No allocation for charger {$id->uuid}");
        }
        return $this->allocations[$id->uuid];
    }

    /** @return array<string, Allocation> */
    public function all(): array
    {
        return $this->allocations;
    }

    public function equals(DesiredStateMap $other): bool
    {
        if (array_keys($this->allocations) !== array_keys($other->allocations)) return false;
        foreach ($this->allocations as $k => $a) {
            if (!$a->equals($other->allocations[$k])) return false;
        }
        return true;
    }
}
