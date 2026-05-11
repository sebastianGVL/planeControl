<?php

namespace App\Domain\Resolver;

use App\Domain\Charger\Charger;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;

final class ResolutionContext
{
    /** @var array<string, Allocation> chargerId.uuid => Allocation */
    private array $allocations = [];

    /** @var array<string, true> chargerId.uuid => true */
    private array $claimed = [];

    private int $remainingBudget;

    /**
     * @param Group $group
     * @param array<string, Charger> $chargers keyed by ChargerId::uuid
     */
    public function __construct(
        public readonly Group $group,
        public readonly array $chargers,
    ) {
        // §5.3 step 1: every charger defaults to its hardware max, no attribution.
        foreach ($chargers as $c) {
            $this->allocations[$c->id->uuid] = new Allocation($c->hardwareMax, null);
        }
        $this->remainingBudget = $group->maxAmperes->value;
    }

    public function isClaimed(ChargerId $id): bool
    {
        return isset($this->claimed[$id->uuid]);
    }

    public function claim(ChargerId $id, int $amperes, ?RuleId $by, bool $consumesBudget): void
    {
        if (isset($this->claimed[$id->uuid])) {
            throw new \LogicException("Charger {$id->uuid} already claimed");
        }
        $this->allocations[$id->uuid] = new Allocation(new Amperes($amperes), $by);
        $this->claimed[$id->uuid] = true;
        if ($consumesBudget) {
            $this->remainingBudget -= $amperes;
        }
    }

    /** @return Charger[] */
    public function unclaimedChargers(): array
    {
        $out = [];
        foreach ($this->chargers as $c) {
            if (!isset($this->claimed[$c->id->uuid])) {
                $out[] = $c;
            }
        }
        return $out;
    }

    public function remainingBudget(): int
    {
        return $this->remainingBudget;
    }

    public function setRemainingBudget(int $value): void
    {
        $this->remainingBudget = $value;
    }

    public function result(): DesiredStateMap
    {
        return new DesiredStateMap($this->allocations);
    }
}
