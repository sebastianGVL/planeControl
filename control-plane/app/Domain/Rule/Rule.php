<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class Rule
{
    public function __construct(
        public RuleId $id,
        public GroupId $groupId,
        public string $source,
        public RuleType $type,
        public int $priority,
        public RuleStatus $status,
        /** @var array<string, mixed> validated params */
        public array $params,
        public ?CarbonImmutable $effectiveFrom,
        public ?CarbonImmutable $effectiveUntil,
        public ?CarbonImmutable $supersededAt,
        public ?string $supersedeReason,
        public ?string $pausedBy,
        public ?string $pauseReason,
        public ?CarbonImmutable $pausedUntil,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    public static function new(
        RuleId $id,
        GroupId $groupId,
        string $source,
        RuleType $type,
        int $priority,
        array $params,
        ?CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
        CarbonImmutable $now,
    ): self {
        return new self(
            $id, $groupId, $source, $type, $priority,
            RuleStatus::Active,
            $params,
            $effectiveFrom, $effectiveUntil,
            supersededAt: null,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }
}
