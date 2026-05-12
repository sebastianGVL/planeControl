<?php

namespace App\Application\Resolver;

use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateDiff;
use App\Domain\Resolver\Resolver;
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
    ) {}

    public function execute(GroupId $groupId): ResolutionReport
    {
        return $this->db->transaction(function () use ($groupId) {
            $newDesired = $this->resolver->resolve($groupId);
            $oldDesired = $this->desiredStates->forGroup($groupId);
            $diff       = DesiredStateDiff::between($oldDesired, $newDesired);

            $this->desiredStates->writeAll($groupId, $newDesired);
            foreach ($diff->changedChargers() as $chargerId) {
                $this->workQueue->enqueueOrMarkDirty($chargerId);
            }

            return new ResolutionReport($groupId, $diff);
        });
    }
}
