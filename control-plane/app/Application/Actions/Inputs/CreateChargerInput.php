<?php

namespace App\Application\Actions\Inputs;

final readonly class CreateChargerInput
{
    public function __construct(
        public string $groupId,
        public string $name,
        public string $externalId,
        public int $hardwareMaxAmperes,
        public bool $confirmationRequired,
    ) {}
}
