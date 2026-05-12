<?php

namespace App\Application\Resolver;

use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateDiff;

final readonly class ResolutionReport
{
    public function __construct(
        public GroupId $groupId,
        public DesiredStateDiff $diff,
    ) {}
}
