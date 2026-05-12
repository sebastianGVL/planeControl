<?php

namespace App\Application\Actions\Inputs;

use Carbon\CarbonImmutable;

final readonly class UpdateRuleInput
{
    public function __construct(
        public string $ruleId,
        public ?int $priority = null,
        /** @var array<string, mixed>|null raw params; if null, unchanged */
        public ?array $params = null,
        public ?CarbonImmutable $effectiveFrom = null,
        public ?CarbonImmutable $effectiveUntil = null,
    ) {}
}
