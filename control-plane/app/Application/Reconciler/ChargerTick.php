<?php

namespace App\Application\Reconciler;

use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Reconciler\BackoffPolicy;
use App\Domain\Reconciler\TickOutcome;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\DesiredStateRepository;
use App\Domain\State\WorkQueueRepository;

final readonly class ChargerTick
{
    public function __construct(
        private ChargerRepository $chargers,
        private DesiredStateRepository $desired,
        private AppliedStateRepository $applied,
        private OcppGatewayClient $gateway,
        private WorkQueueRepository $workQueue,
        private AuditWriter $audit,
        private BackoffPolicy $backoff,
        private Clock $clock,
    ) {}

    public function execute(ChargerId $id): TickOutcome
    {
        $charger = $this->chargers->byId($id);
        $desired = $this->desired->forCharger($id);
        $applied = $this->applied->forCharger($id);

        if ($desired === null) {
            return TickOutcome::NoOp;
        }

        if ($applied->matches($desired)) {
            return TickOutcome::NoOp;
        }

        $started = $this->clock->now();
        try {
            $result = $this->gateway->setLimit(new SetLimitRequest(
                chargerExternalId: $charger->externalId,
                amperes: $desired->amperes->value,
                awaitAck: $charger->confirmationRequired,
            ));

            $appliedAmperes = $charger->confirmationRequired
                ? $result->confirmedAmperes
                : $desired->amperes->value;

            $now = $this->clock->now();
            $this->applied->markApplied($id, $appliedAmperes, $now);
            $this->audit->record(new AuditEvent(
                type: 'apply_attempted',
                chargerId: $id,
                groupId: $charger->groupId,
                ruleId: $desired->sourceRuleId,
                payload: [
                    'ok'       => true,
                    'desired'  => $desired->amperes->value,
                    'applied'  => $appliedAmperes,
                    'duration' => $now->diffInMilliseconds($started),
                ],
                occurredAt: $now,
            ));
            return TickOutcome::Applied;

        } catch (GatewayException $e) {
            $now = $this->clock->now();
            $this->applied->markFailed($id, $e->getMessage(), $now);

            $delayMs = $this->backoff->nextDelayMs($applied->retryCount + 1);
            $this->workQueue->requeueWithDelay($id, $delayMs);

            $this->audit->record(new AuditEvent(
                type: 'apply_attempted',
                chargerId: $id,
                groupId: $charger->groupId,
                ruleId: $desired->sourceRuleId,
                payload: [
                    'ok'       => false,
                    'desired'  => $desired->amperes->value,
                    'error'    => $e->getMessage(),
                    'duration' => $now->diffInMilliseconds($started),
                ],
                occurredAt: $now,
            ));
            return TickOutcome::Failed;
        }
    }
}
