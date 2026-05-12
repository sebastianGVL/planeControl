<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class AuditEvent
{
    public function __construct(
        public string $type,
        public ?ChargerId $chargerId,
        public ?GroupId $groupId,
        public ?RuleId $ruleId,
        public array $payload,
        public CarbonImmutable $occurredAt,
    ) {}
}
