<?php

namespace App\Application\Resolver;

use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateDiff;
use App\Domain\Resolver\Resolver;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\DesiredStateRepository;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class ResolveGroupAction
{
    public function __construct(
        private ConnectionInterface $db,
        private Resolver $resolver,
        private DesiredStateRepository $desiredStates,
        private WorkQueueRepository $workQueue,
        private AuditWriter $audit,
        private Clock $clock,
    ) {}

    public function execute(GroupId $groupId): ResolutionReport
    {
        [$report, $diff, $oldDesired, $newDesired] = $this->db->transaction(function () use ($groupId) {
            $newDesired = $this->resolver->resolve($groupId);
            $oldDesired = $this->desiredStates->forGroup($groupId);
            $diff       = DesiredStateDiff::between($oldDesired, $newDesired);

            $this->desiredStates->writeAll($groupId, $newDesired);
            foreach ($diff->changedChargers() as $chargerId) {
                $this->workQueue->enqueueOrMarkDirty($chargerId);
            }

            return [new ResolutionReport($groupId, $diff), $diff, $oldDesired, $newDesired];
        });

        $now = $this->clock->now();
        foreach ($diff->changedChargers() as $chargerId) {
            $before = $oldDesired[$chargerId->uuid] ?? null;
            $after  = $newDesired->all()[$chargerId->uuid] ?? null;
            $this->audit->record(new AuditEvent(
                type: 'desired_changed',
                chargerId: $chargerId,
                groupId: $groupId,
                ruleId: $after?->sourceRuleId,
                payload: [
                    'before'         => $before?->amperes?->value,
                    'after'          => $after?->amperes?->value,
                    'source_rule_id' => $after?->sourceRuleId?->uuid,
                ],
                occurredAt: $now,
            ));
        }

        return $report;
    }
}
