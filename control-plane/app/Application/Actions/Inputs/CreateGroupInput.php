<?php

namespace App\Application\Actions\Inputs;

final readonly class CreateGroupInput
{
    public function __construct(
        public string $name,
        public int $maxAmperes,
    ) {}
}
