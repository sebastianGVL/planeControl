<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use Carbon\CarbonImmutable;

final readonly class AppliedStateRow
{
    public function __construct(
        public ChargerId $chargerId,
        public ?int $amperes,
        public ?CarbonImmutable $appliedAt,
        public int $retryCount,
        public ?string $lastError,
        public bool $dirty,
        public ?CarbonImmutable $nextAttemptAt,
    ) {}

    public function matches(DesiredStateRow $desired): bool
    {
        return $this->amperes !== null
            && $this->amperes === $desired->amperes->value;
    }
}
