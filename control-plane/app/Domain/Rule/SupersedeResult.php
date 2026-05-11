<?php

namespace App\Domain\Rule;

final readonly class SupersedeResult
{
    public function __construct(public int $supersededCount) {}
}
