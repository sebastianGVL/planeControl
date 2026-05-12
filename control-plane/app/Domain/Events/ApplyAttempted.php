<?php

namespace App\Domain\Events;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

/**
 * Domain event emitted by `ChargerTick::execute()` on every gateway attempt (§10.1).
 *
 * Construct via the factory methods so success/failure shapes are never mixed up.
 */
final readonly class ApplyAttempted
{
    private function __construct(
        public ChargerId $chargerId,
        public GroupId $groupId,
        public ?RuleId $sourceRuleId,
        public int $desiredAmperes,
        public ?int $appliedAmperes,
        public bool $ok,
        public ?string $errorMessage,
        public int $durationMs,
        public CarbonImmutable $occurredAt,
    ) {}

    public static function success(
        ChargerId $chargerId,
        GroupId $groupId,
        ?RuleId $sourceRuleId,
        int $desiredAmperes,
        int $appliedAmperes,
        int $durationMs,
        CarbonImmutable $occurredAt,
    ): self {
        return new self(
            $chargerId, $groupId, $sourceRuleId,
            desiredAmperes: $desiredAmperes,
            appliedAmperes: $appliedAmperes,
            ok: true,
            errorMessage: null,
            durationMs: $durationMs,
            occurredAt: $occurredAt,
        );
    }

    public static function failure(
        ChargerId $chargerId,
        GroupId $groupId,
        ?RuleId $sourceRuleId,
        int $desiredAmperes,
        string $errorMessage,
        int $durationMs,
        CarbonImmutable $occurredAt,
    ): self {
        return new self(
            $chargerId, $groupId, $sourceRuleId,
            desiredAmperes: $desiredAmperes,
            appliedAmperes: null,
            ok: false,
            errorMessage: $errorMessage,
            durationMs: $durationMs,
            occurredAt: $occurredAt,
        );
    }
}
