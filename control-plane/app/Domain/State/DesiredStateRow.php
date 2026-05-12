<?php

namespace App\Domain\State;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class DesiredStateRow
{
    public function __construct(
        public ChargerId $chargerId,
        public Amperes $amperes,
        public ?RuleId $sourceRuleId,
        public CarbonImmutable $updatedAt,
    ) {}
}
