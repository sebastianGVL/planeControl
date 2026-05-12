<?php

namespace App\Domain\Resolver;

use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\State\DesiredStateRow;

final class DesiredStateDiff
{
    /** @var ChargerId[] */
    private array $changed;

    private function __construct(array $changed)
    {
        $this->changed = $changed;
    }

    /**
     * @param array<string, DesiredStateRow> $oldDesired keyed by ChargerId::uuid
     */
    public static function between(array $oldDesired, DesiredStateMap $newDesired): self
    {
        $changed = [];
        foreach ($newDesired->all() as $chargerIdStr => $newAlloc) {
            $cid = new ChargerId($chargerIdStr);
            $existing = $oldDesired[$chargerIdStr] ?? null;

            if ($existing === null) {
                $changed[] = $cid;
                continue;
            }

            // Compare both amperage AND source-rule attribution.
            $sameAmperes = $existing->amperes->equals($newAlloc->amperes);
            $sameSource  = self::sameRuleId($existing->sourceRuleId, $newAlloc->sourceRuleId);
            if (!$sameAmperes || !$sameSource) {
                $changed[] = $cid;
            }
        }
        return new self($changed);
    }

    /** @return ChargerId[] */
    public function changedChargers(): array
    {
        return $this->changed;
    }

    private static function sameRuleId(?RuleId $a, ?RuleId $b): bool
    {
        if ($a === null && $b === null) return true;
        if ($a === null || $b === null) return false;
        return $a->equals($b);
    }
}
