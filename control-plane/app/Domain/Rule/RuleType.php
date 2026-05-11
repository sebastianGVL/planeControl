<?php

namespace App\Domain\Rule;

enum RuleType: string
{
    case FixedCap     = 'fixed_cap';
    case EvenSplit    = 'even_split';
    case Exclude      = 'exclude';
    case Reserve      = 'reserve';
    case ScheduledCap = 'scheduled_cap';
}
