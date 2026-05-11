<?php

namespace App\Domain\Rule;

enum RuleStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
}
