<?php

namespace App\Providers;

use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Clock;
use App\Domain\Common\SystemClock;
use App\Domain\Group\GroupRepository;
use App\Domain\Resolver\EligibilityFilter;
use App\Domain\Resolver\Specifications\NotPaused;
use App\Domain\Resolver\Specifications\NotSuperseded;
use App\Domain\Resolver\Specifications\WithinEffectiveWindow;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\Rule\Strategies\EvenSplitStrategy;
use App\Domain\Rule\Strategies\ExcludeStrategy;
use App\Domain\Rule\Strategies\FixedCapStrategy;
use App\Domain\Rule\Strategies\ReserveStrategy;
use App\Domain\Rule\Strategies\ScheduledCapStrategy;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentChargerRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentOutboxRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentScheduledReconcileRepository;
use Illuminate\Support\ServiceProvider;

final class DomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Time abstraction (§D.3.1). Production binds SystemClock; tests can rebind to FakeClock.
        $this->app->singleton(Clock::class, SystemClock::class);

        // Domain repositories → Eloquent implementations.
        $this->app->bind(GroupRepository::class,               EloquentGroupRepository::class);
        $this->app->bind(ChargerRepository::class,             EloquentChargerRepository::class);
        $this->app->bind(RuleRepository::class,                EloquentRuleRepository::class);
        $this->app->bind(OutboxRepository::class,              EloquentOutboxRepository::class);
        $this->app->bind(ScheduledReconcileRepository::class,  EloquentScheduledReconcileRepository::class);
        $this->app->bind(\App\Domain\State\DesiredStateRepository::class,      \App\Infrastructure\Persistence\Eloquent\EloquentDesiredStateRepository::class);
        $this->app->bind(\App\Domain\State\AppliedStateRepository::class,      \App\Infrastructure\Persistence\Eloquent\EloquentAppliedStateRepository::class);
        $this->app->bind(\App\Domain\State\WorkQueueRepository::class,         \App\Infrastructure\Persistence\Eloquent\EloquentWorkQueueRepository::class);
        $this->app->singleton(\App\Domain\State\AuditWriter::class, function ($app) {
            return new \App\Infrastructure\Audit\BufferedAuditWriter(
                maxBuffer: $app['config']['control_plane.audit.buffer_size'],
            );
        });
        $this->app->singleton(\App\Infrastructure\Audit\BufferedAuditWriter::class, function ($app) {
            return $app->make(\App\Domain\State\AuditWriter::class);
        });

        // Strategy pattern — type → strategy. Factory + Open/Closed point.
        $this->app->singleton(RuleStrategyRegistry::class, function () {
            return new RuleStrategyRegistry([
                new FixedCapStrategy(),
                new EvenSplitStrategy(),
                new ExcludeStrategy(),
                new ReserveStrategy(),
                new ScheduledCapStrategy(),
            ]);
        });

        // Specification pattern — composed eligibility predicates.
        $this->app->singleton(EligibilityFilter::class, fn() => new EligibilityFilter([
            new NotPaused(),
            new NotSuperseded(),
            new WithinEffectiveWindow(),
        ]));

        $this->app->singleton(\App\Domain\Reconciler\BackoffPolicy::class, function ($app) {
            return new \App\Domain\Reconciler\ExponentialBackoffPolicy(
                startMs: $app['config']['control_plane.backoff.start_ms'],
                capMs:   $app['config']['control_plane.backoff.cap_ms'],
            );
        });

        $this->app->bind(\App\Domain\Ocpp\OcppGatewayClient::class, function ($app) {
            return new \App\Infrastructure\Ocpp\HttpOcppGatewayClient(
                baseUrl: $app['config']['control_plane.gateway.base_url'],
                timeoutMs: $app['config']['control_plane.gateway.timeout_ms'],
            );
        });

        $this->app->extend(\App\Domain\Ocpp\OcppGatewayClient::class, function ($inner) {
            return new \App\Infrastructure\Ocpp\TimingGatewayDecorator($inner);
        });
        $this->app->extend(\App\Domain\Ocpp\OcppGatewayClient::class, function ($inner) {
            return new \App\Infrastructure\Ocpp\LoggingGatewayDecorator($inner);
        });

        $this->app->singleton(\App\Domain\Sharding\ShardOwnership::class, function ($app) {
            if ($app['config']['control_plane.single_pod']) {
                return new \App\Domain\Sharding\AllShardsOwnership(
                    shardCount: (int) $app['config']['control_plane.shard_count'],
                );
            }
            return new \App\Infrastructure\Sharding\LeaseBasedShardOwnership(
                podId:      $app['config']['control_plane.pod_id'],
                shardCount: (int) $app['config']['control_plane.shard_count'],
            );
        });

        $this->app->bind(\App\Infrastructure\Sharding\ShardClaimer::class, function ($app) {
            return new \App\Infrastructure\Sharding\ShardClaimer(
                podId:           $app['config']['control_plane.pod_id'],
                shardCount:      (int) $app['config']['control_plane.shard_count'],
                leaseTtlSeconds: (int) $app['config']['control_plane.shards.lease_ttl_seconds'],
            );
        });

        $this->app->bind(\App\Infrastructure\Outbox\OutboxPoller::class, function ($app) {
            return new \App\Infrastructure\Outbox\OutboxPoller(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                shards:    $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:       $app['log'],
                audit:     $app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class),
                batchSize: $app['config']['control_plane.outbox.batch_size'],
            );
        });

        $this->app->bind(\App\Infrastructure\Reconciler\ReconcilerWorker::class, function ($app) {
            return new \App\Infrastructure\Reconciler\ReconcilerWorker(
                db:          $app[\Illuminate\Database\ConnectionInterface::class],
                tick:        $app->make(\App\Application\Reconciler\ChargerTick::class),
                shards:      $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:         $app['log'],
                workerId:    $app['config']['control_plane.pod_id'] . ':worker',
                audit:       $app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class),
                concurrency: $app['config']['control_plane.reconciler.concurrency'],
            );
        });

        $this->app->bind(\App\Infrastructure\Scheduler\SchedulerSweeper::class, function ($app) {
            return new \App\Infrastructure\Scheduler\SchedulerSweeper(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                shards:    $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:       $app['log'],
                rules:     $app->make(\App\Domain\Rule\RuleRepository::class),
                audit:     $app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class),
                batchSize: $app['config']['control_plane.scheduler.batch_size'],
            );
        });
    }
}
