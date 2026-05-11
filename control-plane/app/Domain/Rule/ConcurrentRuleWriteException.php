<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;

final class ConcurrentRuleWriteException extends \RuntimeException
{
    public function __construct(
        public readonly string $source,
        public readonly GroupId $groupId,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            "Concurrent write for (group={$groupId->uuid}, source={$source})",
            previous: $previous,
        );
    }
}
