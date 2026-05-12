<?php

namespace App\Application\Actions\Inputs;

use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;

final readonly class CreateRuleInput
{
    public function __construct(
        public string $groupId,
        public string $source,
        public RuleType $type,
        public int $priority,
        /** @var array<string, mixed> raw params; strategy validates */
        public array $params,
        public ?CarbonImmutable $effectiveFrom = null,
        public ?CarbonImmutable $effectiveUntil = null,
    ) {}
}
