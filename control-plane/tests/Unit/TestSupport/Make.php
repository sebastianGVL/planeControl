<?php

namespace Tests\Unit\TestSupport;

use App\Domain\Charger\Charger;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;

final class Make
{
    public static function group(int $maxAmperes, ?GroupId $id = null): Group
    {
        return Group::new($id ?? GroupId::generate(), 'g', new Amperes($maxAmperes), CarbonImmutable::now());
    }

    public static function charger(GroupId $gid, int $hwMax, ?ChargerId $id = null, bool $confirmationRequired = false): Charger
    {
        $now = CarbonImmutable::now();
        return new Charger(
            id: $id ?? ChargerId::generate(),
            groupId: $gid,
            name: 'c',
            externalId: 'ext-'.bin2hex(random_bytes(4)),
            hardwareMax: new Amperes($hwMax),
            confirmationRequired: $confirmationRequired,
            createdAt: $now, updatedAt: $now,
        );
    }

    /** @param array<string, mixed> $params */
    public static function rule(
        GroupId $gid,
        RuleType $type,
        int $priority,
        array $params = [],
        ?string $source = null,
        ?CarbonImmutable $effectiveFrom = null,
        ?CarbonImmutable $effectiveUntil = null,
        ?CarbonImmutable $now = null,
        ?RuleId $id = null,
        RuleStatus $status = RuleStatus::Active,
    ): Rule {
        $now = $now ?? CarbonImmutable::now();
        return new Rule(
            id: $id ?? RuleId::generate(),
            groupId: $gid,
            source: $source ?? 'src-'.bin2hex(random_bytes(3)),
            type: $type,
            priority: $priority,
            status: $status,
            params: $params,
            effectiveFrom: $effectiveFrom,
            effectiveUntil: $effectiveUntil,
            supersededAt: null,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }
}
