<?php

namespace App\Application\Actions\Inputs;

use Carbon\CarbonImmutable;

final readonly class PauseRuleInput
{
    public function __construct(
        public string $ruleId,
        public ?string $by = null,
        public ?string $reason = null,
        public ?CarbonImmutable $until = null,
    ) {}
}
