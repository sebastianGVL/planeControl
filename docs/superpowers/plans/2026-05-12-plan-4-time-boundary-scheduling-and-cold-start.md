# Plan 4 — Time-Boundary Scheduling & Cold-Start Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Wire the consumer side of `scheduled_reconciles` so time-bounded rules fire at the right moment without any external signal, and add `boot:converge` so a cold start re-enqueues every charger to repair drift. Acceptance scenarios S6 (scheduled cap activates/deactivates), S7 (rule expiry), and S10 (cold-start convergence) pass against the running stack.

**Architecture:** Two new infrastructure pieces. (a) `SchedulerSweeper` polls `scheduled_reconciles` for `fire_at <= now()` with `SELECT … FOR UPDATE SKIP LOCKED`, marks rows `fired_at`, then calls `ResolveGroupAction` for each touched group. Wired into a long-running `scheduler:sweep` artisan command at 1 s idle poll (§8 time-boundary precision < 2 s p99). (b) `BootConverge` artisan command runs once at pod start, enumerates all owned chargers, and calls `WorkQueueRepository::enqueueOrMarkDirty` for each so the reconciler picks up any drift between desired and applied. Acceptance tests use **real wall-clock waits** (1–3 second windows) — adding clock mocking would be more complexity than the few extra seconds of test runtime warrants.

**Tech Stack:** Laravel 12, PHP 8.3, PostgreSQL 16, PHPUnit 11. No new dependencies.

**Spec section coverage:** §3.6 durable wake-ups (now consumed, not just written), §4.5 scheduled cap evaluation at boundary firing (Plan 1 strategy already correct; this plan makes the boundary actually trigger a resolve), §6.6 time-bounded rules — `effective_until` and scheduled-cap `from/to` boundaries fire without external signal, §8 time-boundary precision < 2 s p99, §9.4 process restart self-correction (every charger re-enqueued on boot), §15 S6, S7, S10.

**Plans 1–3 prerequisites (already in `main`):** Domain layer with `ScheduledReconcileRepository` interface + `EloquentScheduledReconcileRepository` impl writing rows on rule creation. Full resolution + reconciliation pipeline live. Mock OCPP gateway. AcceptanceTestCase with `pumpDaemons()`. 200 tests green.

**Reference design:** [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](../specs/2026-05-11-ev-charger-control-plane-design.md). Section refs (`§4.3`) reference `spec.md` unless noted §D.x.

---

## What Plan 4 does NOT do (deferred to Plan 5)

- **Horizontal sharding.** The sweeper polls ALL `scheduled_reconciles` rows (whole fleet). Plan 5 scopes by owned shards.
- **Multi-pod boot:converge.** Each pod re-enqueues its own owned chargers. Plan 5's shard ownership decides who owns what.

---

## File map

**Infrastructure**
- `control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php` — single-tick scheduler logic

**Console**
- `control-plane/app/Console/Commands/SchedulerSweep.php` — long-running daemon
- `control-plane/app/Console/Commands/BootConverge.php` — one-shot cold-start command

**Service-provider wiring**
- `control-plane/app/Providers/DomainServiceProvider.php` — bind `SchedulerSweeper`

**Acceptance test base**
- `control-plane/tests/Acceptance/AcceptanceTestCase.php` — add `pumpScheduler()` helper that includes the scheduler sweeper

**Tests**
- `control-plane/tests/Feature/Infrastructure/SchedulerSweeperTest.php`
- `control-plane/tests/Feature/Console/BootConvergeTest.php`
- `control-plane/tests/Acceptance/S6_ScheduledCapTest.php`
- `control-plane/tests/Acceptance/S7_RuleExpiryTest.php`
- `control-plane/tests/Acceptance/S10_ColdStartConvergenceTest.php`

---

## How to read this plan

Every task is one self-contained TDD cycle: failing test → implement → passing test → commit. Code blocks are the exact code to paste — no placeholders.

Acceptance tests use real wall-clock waits (`usleep`). They're slower than the Plans 1–3 acceptance tests (~2–5 s each instead of <1 s) but avoid clock-mocking complexity. S6 + S7 + S10 together add ~20–30 seconds to the full acceptance suite.

Run commands from `/Users/sebastian/Development/centerTraffic/`. Postgres + mock-ocpp-gateway must be up (`make up`).

---

# Phase A — SchedulerSweeper

### Task 1: SchedulerSweeper class

**Files:**
- Create: `control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php`
- Modify: `control-plane/app/Providers/DomainServiceProvider.php` (bind SchedulerSweeper)
- Test: `control-plane/tests/Feature/Infrastructure/SchedulerSweeperTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/SchedulerSweeperTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Scheduler\SchedulerSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SchedulerSweeperTest extends TestCase
{
    use RefreshDatabase;

    private function bootstrapGroupAndCharger(): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return [$g, $c];
    }

    private function insertScheduled(GroupId $g, CarbonImmutable $fireAt, ?RuleId $ruleId = null): string
    {
        $id = \Ramsey\Uuid\Uuid::uuid4()->toString();
        DB::table('scheduled_reconciles')->insert([
            'id'              => $id,
            'group_id'        => $g->uuid,
            'fire_at'         => $fireAt,
            'reason'          => 'test',
            'source_rule_id'  => $ruleId?->uuid,
        ]);
        return $id;
    }

    public function test_tick_with_empty_table_processes_zero(): void
    {
        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_ignores_future_rows(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->addHour());

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(0, $processed);

        $row = DB::table('scheduled_reconciles')->first();
        $this->assertNull($row->fired_at);
    }

    public function test_tick_fires_due_rows_and_marks_fired_at(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond());

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(1, $processed);

        $row = DB::table('scheduled_reconciles')->first();
        $this->assertNotNull($row->fired_at);
    }

    public function test_tick_triggers_resolve_for_each_touched_group(): void
    {
        // Create a rule for charger c1 with priority 800. After the scheduler fires the
        // wake-up, ResolveGroupAction must produce desired_states for the group's chargers.
        [$g, $c] = $this->bootstrapGroupAndCharger();
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 7],
        ));

        // Drain the outbox so desired_states reflects the rule, then truncate.
        $this->app->make(\App\Infrastructure\Outbox\OutboxPoller::class)->tick();
        DB::table('desired_states')->truncate();
        DB::table('charger_work_queue')->truncate();

        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond(), $rule->id);

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(1, $processed);

        // Resolver should have re-run for the group, producing a desired_state.
        $this->assertSame(7, (int) DB::table('desired_states')
            ->where('charger_id', $c->id->uuid)->value('amperes'));
    }

    public function test_tick_does_not_refire_already_fired_rows(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond());

        $this->app->make(SchedulerSweeper::class)->tick();
        $second = $this->app->make(SchedulerSweeper::class)->tick();

        $this->assertSame(0, $second, 'fired rows must not be processed twice');
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SchedulerSweeperTest
```

Expected: class-not-found errors.

- [ ] **Step 3: Implement SchedulerSweeper**

`control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php`:

```php
<?php

namespace App\Infrastructure\Scheduler;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Single tick of the scheduled-reconcile sweeper (§3.6, §6.6).
 *
 * Claims due rows from `scheduled_reconciles` with `SELECT ... FOR UPDATE SKIP LOCKED`,
 * marks them fired_at in the same transaction, then calls `ResolveGroupAction` once per
 * touched group OUTSIDE the claim transaction (so a slow resolve doesn't hold the sweep
 * lock). Multiple boundaries for the same group within one batch coalesce into one
 * resolve invocation.
 */
final class SchedulerSweeper
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    /**
     * @return int rows fired this tick (0 means idle).
     */
    public function tick(): int
    {
        $touched = $this->db->transaction(function () {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM scheduled_reconciles
                WHERE fired_at IS NULL AND fire_at <= now()
                ORDER BY fire_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, [$this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('scheduled_reconciles')
                ->whereIn('id', $ids)
                ->update(['fired_at' => now()]);

            return $rows;
        });

        if (empty($touched)) return 0;

        $byGroup = [];
        foreach ($touched as $row) {
            $byGroup[$row->group_id] = true;
        }
        foreach (array_keys($byGroup) as $gid) {
            try {
                $this->resolve->execute(new GroupId($gid));
            } catch (\Throwable $e) {
                $this->log->error('scheduler_sweeper:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return count($touched);
    }
}
```

- [ ] **Step 4: Bind SchedulerSweeper in DomainServiceProvider**

Edit `control-plane/app/Providers/DomainServiceProvider.php`. Add to `register()`:

```php
        $this->app->bind(\App\Infrastructure\Scheduler\SchedulerSweeper::class, function ($app) {
            return new \App\Infrastructure\Scheduler\SchedulerSweeper(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                log:       $app['log'],
                batchSize: $app['config']['control_plane.scheduler.batch_size'],
            );
        });
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SchedulerSweeperTest
```

Expected: `OK (5 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/SchedulerSweeperTest.php
git commit -m "feat(infra): add SchedulerSweeper (SKIP LOCKED claim + per-group resolve)"
```

---

### Task 2: scheduler:sweep artisan command

**Files:**
- Create: `control-plane/app/Console/Commands/SchedulerSweep.php`

Long-running daemon — same shape as Plan 3's `outbox:work` and `reconciler:work`. 1 s idle poll per `control_plane.scheduler.idle_poll_ms`.

- [ ] **Step 1: Implement**

`control-plane/app/Console/Commands/SchedulerSweep.php`:

```php
<?php

namespace App\Console\Commands;

use App\Infrastructure\Scheduler\SchedulerSweeper;
use Illuminate\Console\Command;

final class SchedulerSweep extends Command
{
    protected $signature = 'scheduler:sweep';
    protected $description = 'Long-running daemon: fire due scheduled_reconciles and trigger resolves';

    private bool $shouldShutdown = false;

    public function handle(SchedulerSweeper $sweeper): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.scheduler.idle_poll_ms', 1000);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("scheduler:sweep started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $sweeper->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);
            }
        }

        $this->info('scheduler:sweep shutting down cleanly');
        return self::SUCCESS;
    }
}
```

- [ ] **Step 2: Verify command registered**

```bash
cd control-plane && php artisan list | grep scheduler
```

Expected: `scheduler:sweep    Long-running daemon: ...`.

- [ ] **Step 3: Commit**

```bash
git add control-plane/app/Console/Commands/SchedulerSweep.php
git commit -m "feat(console): add scheduler:sweep daemon command"
```

---

# Phase B — Cold-start convergence

### Task 3: BootConverge command

**Files:**
- Create: `control-plane/app/Console/Commands/BootConverge.php`
- Test: `control-plane/tests/Feature/Console/BootConvergeTest.php`

§9.4 + §S10: on pod start, enumerate every charger and signal the work queue. Re-applies any drift between `desired_state` and `applied_state`.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Console/BootConvergeTest.php`:

```php
<?php

namespace Tests\Feature\Console;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BootConvergeTest extends TestCase
{
    use RefreshDatabase;

    public function test_enqueues_every_charger_in_every_group(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));
        $create = $this->app->make(CreateChargerAction::class);
        $cA = $create->execute(new CreateChargerInput($g1->id->uuid, 'a', 'sn-a', 32, false));
        $cB = $create->execute(new CreateChargerInput($g1->id->uuid, 'b', 'sn-b', 32, false));
        $cC = $create->execute(new CreateChargerInput($g2->id->uuid, 'c', 'sn-c', 32, false));

        DB::table('charger_work_queue')->truncate();

        $exitCode = $this->artisan('boot:converge')->run();
        $this->assertSame(0, $exitCode);

        $uuids = DB::table('charger_work_queue')->pluck('charger_id')->all();
        $this->assertContains($cA->id->uuid, $uuids);
        $this->assertContains($cB->id->uuid, $uuids);
        $this->assertContains($cC->id->uuid, $uuids);
        $this->assertCount(3, $uuids);
    }

    public function test_idempotent_when_chargers_already_queued(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-x', 32, false,
        ));

        $this->artisan('boot:converge')->run();
        $this->artisan('boot:converge')->run();

        $this->assertSame(1, DB::table('charger_work_queue')->count(),
            '§7.3: re-running boot:converge must not duplicate queue rows');
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement BootConverge**

`control-plane/app/Console/Commands/BootConverge.php`:

```php
<?php

namespace App\Console\Commands;

use App\Domain\Common\ChargerId;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BootConverge extends Command
{
    protected $signature = 'boot:converge';
    protected $description = 'One-shot: re-enqueue every charger to repair drift after a process restart (§9.4, §S10)';

    public function handle(WorkQueueRepository $workQueue): int
    {
        $count = 0;
        DB::table('chargers')->orderBy('id')->chunk(500, function ($rows) use ($workQueue, &$count) {
            foreach ($rows as $r) {
                $workQueue->enqueueOrMarkDirty(new ChargerId($r->id));
                $count++;
            }
        });

        $this->info("boot:converge enqueued $count chargers");
        return self::SUCCESS;
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=BootConvergeTest
```

Expected: `OK (2 tests, ...)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Console/Commands/BootConverge.php \
        control-plane/tests/Feature/Console/BootConvergeTest.php
git commit -m "feat(console): add boot:converge cold-start command"
```

---

# Phase C — Acceptance test base updates

### Task 4: AcceptanceTestCase pumpScheduler helper

**Files:**
- Modify: `control-plane/tests/Acceptance/AcceptanceTestCase.php`

Add a `pumpScheduler()` helper that includes the scheduler sweeper, and a `pumpAllDaemons()` that pumps scheduler then outbox then reconciler then audit. S6, S7, S10 use these.

- [ ] **Step 1: Edit AcceptanceTestCase.php**

Open `control-plane/tests/Acceptance/AcceptanceTestCase.php`. Add the import:

```php
use App\Infrastructure\Scheduler\SchedulerSweeper;
```

Add two new methods after the existing `pumpDaemons()` method:

```php
    /**
     * Run one tick of the scheduler sweeper. Use when a test depends on a scheduled wake-up
     * having fired (e.g. an `effectiveUntil` boundary or a scheduled-cap period boundary).
     */
    protected function pumpScheduler(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(SchedulerSweeper::class)->tick();
        }
    }

    /**
     * Full pump: scheduler → outbox → reconciler → audit, in order, $cycles times.
     * Order matters: scheduler may write outbox-event-equivalents (it calls ResolveGroupAction
     * directly, which writes desired_states and signals the work queue), so outbox can be
     * empty for these but reconciler still needs to drain the queue.
     */
    protected function pumpAllDaemons(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(SchedulerSweeper::class)->tick();
            $this->app->make(\App\Infrastructure\Outbox\OutboxPoller::class)->tick();
            $this->app->make(\App\Infrastructure\Reconciler\ReconcilerWorker::class)->tick();
            $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();
        }
    }
```

- [ ] **Step 2: Verify other tests still pass**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: existing 7 acceptance tests (S1–S5, S8, S9) still green.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/AcceptanceTestCase.php
git commit -m "test(acceptance): add pumpScheduler and pumpAllDaemons helpers"
```

---

# Phase D — Acceptance scenarios S6, S7, S10

### Task 5: S6 — Scheduled cap activates and deactivates

**Files:**
- Create: `control-plane/tests/Acceptance/S6_ScheduledCapTest.php`

§S6: "Charger X, no rules. Action: create scheduledCap for X with one period from now+1s to now+3s, amperes=5. Expect: charger X is at default (hardware max) until period starts; within 2s charger X is at 5A during period; within 2s of period end charger X returns to default."

Plan 4 uses shorter windows (1–3 seconds) than the spec's 10–15 seconds — the spec's wider windows are designed for production manual testing. Real wall-clock waits make this test run for ~5 seconds total.

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S6_ScheduledCapTest.php`:

```php
<?php

namespace Tests\Acceptance;

use Carbon\CarbonImmutable;

final class S6_ScheduledCapTest extends AcceptanceTestCase
{
    public function test_scheduled_cap_activates_at_start_and_deactivates_at_end(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S6-X', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];
        $xExt = $bootstrap['chargers']['X']['external_id'];

        $start = CarbonImmutable::now()->addSeconds(2);
        $end   = $start->addSeconds(2);

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'tariff', 'type' => 'scheduled_cap', 'priority' => 500,
            'params' => [
                'target_charger_id' => $xId,
                'periods' => [[
                    'from'    => $start->toIso8601String(),
                    'to'      => $end->toIso8601String(),
                    'amperes' => 5,
                ]],
            ],
        ])->assertStatus(201);

        // Before the period starts: charger should be at hardware max (default).
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($xExt, 32);

        // Wait until inside the period, then pump.
        $sleepUntilInsidePeriod = $start->diffInRealMicroseconds(CarbonImmutable::now(), absolute: false);
        if ($sleepUntilInsidePeriod > 0) usleep((int) $sleepUntilInsidePeriod + 100_000);

        $this->pumpAllDaemons();

        // Inside the period: charger should now be at 5A.
        $callsToX = $this->gatewayCalls($xExt);
        $insidePeriodCalls = array_filter($callsToX, fn($c) => $c['amperes'] === 5);
        $this->assertNotEmpty($insidePeriodCalls,
            "expected gateway call at 5A during scheduled period; got: " . json_encode($callsToX));

        // Wait until after the period, then pump.
        $sleepUntilAfterPeriod = $end->diffInRealMicroseconds(CarbonImmutable::now(), absolute: false);
        if ($sleepUntilAfterPeriod > 0) usleep((int) $sleepUntilAfterPeriod + 100_000);

        $this->pumpAllDaemons();

        // After the period: charger returns to default (hardware max = 32).
        $callsToX = $this->gatewayCalls($xExt);
        $latest = end($callsToX);
        $this->assertSame(32, $latest['amperes'],
            "expected gateway to return to 32A after scheduled period ends; latest call: " . json_encode($latest));
    }
}
```

- [ ] **Step 2: Run**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: `OK (8 tests, ...)` — 7 prior + 1 new. If S6 is flaky on timing, increase the windows from 2s to 3s.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/S6_ScheduledCapTest.php
git commit -m "test(acceptance): S6 — scheduled cap activates and deactivates"
```

---

### Task 6: S7 — Time-bounded rule expiry

**Files:**
- Create: `control-plane/tests/Acceptance/S7_RuleExpiryTest.php`

§S7: "Charger Y, no rules. Action: create fixedCap for Y, amperes=12, effectiveUntil = now+10s. Expect: for 10s charger Y is at 12A; within 2s of expiry charger Y returns to default. No external signal is required to trigger this."

Plan 4 uses 2-second windows for test speed.

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S7_RuleExpiryTest.php`:

```php
<?php

namespace Tests\Acceptance;

use Carbon\CarbonImmutable;

final class S7_RuleExpiryTest extends AcceptanceTestCase
{
    public function test_time_bounded_rule_expires_via_scheduler_without_external_signal(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'Y' => ['external_id' => 'OCPP-S7-Y', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $yId = $bootstrap['chargers']['Y']['id'];
        $yExt = $bootstrap['chargers']['Y']['external_id'];

        $expiresAt = CarbonImmutable::now()->addSeconds(2);

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $yId, 'amperes' => 12],
            'effective_until' => $expiresAt->toIso8601String(),
        ])->assertStatus(201);

        // Before expiry: charger at 12A.
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($yExt, 12);

        // Wait past the expiry, then pump (NO new HTTP call or rule operation).
        $sleepPastExpiry = $expiresAt->diffInRealMicroseconds(CarbonImmutable::now(), absolute: false);
        if ($sleepPastExpiry > 0) usleep((int) $sleepPastExpiry + 200_000);

        // The scheduler must fire the expiry wake-up on its own — no rule update, no API call.
        $this->pumpAllDaemons();

        // Charger should now be at hardware max again (default after rule expires).
        $callsToY = $this->gatewayCalls($yExt);
        $latest = end($callsToY);
        $this->assertSame(32, $latest['amperes'],
            "expected charger Y to return to 32A after rule expiry; latest call: " . json_encode($latest));
    }
}
```

- [ ] **Step 2: Run**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: 9 tests green.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/S7_RuleExpiryTest.php
git commit -m "test(acceptance): S7 — time-bounded rule expires without external signal"
```

---

### Task 7: S10 — Cold-start convergence

**Files:**
- Create: `control-plane/tests/Acceptance/S10_ColdStartConvergenceTest.php`

§S10: "Stop the control plane, restart it. While stopped, modify applied_state for charger Z to a wrong value. Expect: within 10s of restart, charger Z's applied state is corrected to match desired state (one downstream call observed)."

We simulate "process restart" by:
1. Bootstrapping a rule and pumping daemons → applied_state matches desired
2. Manually corrupting `applied_states.amperes` to a wrong value
3. Truncating `charger_work_queue` (simulating that in-memory work was lost on restart)
4. Calling `boot:converge` (the cold-start command)
5. Pumping → the reconciler must observe the corrupted applied vs desired and dispatch

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S10_ColdStartConvergenceTest.php`:

```php
<?php

namespace Tests\Acceptance;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class S10_ColdStartConvergenceTest extends AcceptanceTestCase
{
    public function test_cold_start_re_enqueues_chargers_and_corrects_drift(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'Z' => ['external_id' => 'OCPP-S10-Z', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $zId = $bootstrap['chargers']['Z']['id'];
        $zExt = $bootstrap['chargers']['Z']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'src', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $zId, 'amperes' => 11],
        ])->assertStatus(201);

        // Initial pump: applied_state should now equal desired = 11.
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($zExt, 11);

        // Simulate a "while stopped" event: corrupt applied_state to a wrong value
        // and truncate the work queue (simulating lost in-memory work on restart).
        DB::table('applied_states')->where('charger_id', $zId)->update([
            'amperes' => 99,    // diverges from desired = 11
        ]);
        DB::table('charger_work_queue')->truncate();
        $this->resetGateway();   // clear call log to assert only the post-restart call

        // Cold-start: re-enqueue every charger.
        Artisan::call('boot:converge');

        // The work queue should now have charger Z enqueued.
        $this->assertSame(1, DB::table('charger_work_queue')
            ->where('charger_id', $zId)->count(),
            'boot:converge must enqueue every charger');

        // Pump the reconciler — it should observe drift (applied=99, desired=11) and dispatch.
        $this->pumpAllDaemons();

        // Exactly one gateway call to charger Z, at the desired value (11).
        $callsToZ = $this->gatewayCalls($zExt);
        $this->assertCount(1, $callsToZ,
            "expected exactly one gateway call after boot:converge; got: " . json_encode($callsToZ));
        $this->assertSame(11, $callsToZ[0]['amperes']);

        // applied_state should now be corrected to 11.
        $applied = DB::table('applied_states')->where('charger_id', $zId)->first();
        $this->assertSame(11, (int) $applied->amperes);
    }
}
```

- [ ] **Step 2: Run**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: 10 tests green.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/S10_ColdStartConvergenceTest.php
git commit -m "test(acceptance): S10 — cold-start re-enqueues and corrects drift"
```

---

# Phase E — Closeout

### Task 8: Full suite + README + tag

**Files:**
- Modify: `/Users/sebastian/Development/centerTraffic/README.md`

- [ ] **Step 1: Run all suites**

```bash
cd /Users/sebastian/Development/centerTraffic
make test-unit
make test-feature
make test-acceptance
```

All three must be green. Expected counts:
- Unit: 79 (unchanged from Plan 3)
- Feature: 114 prior + 5 (T1) + 2 (T3) = ~121
- Acceptance: 7 prior + 3 (S6, S7, S10) = 10

- [ ] **Step 2: Update README**

Edit `/Users/sebastian/Development/centerTraffic/README.md`. Update the "Plan status" section:

```markdown
- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway
- ✅ Plan 4 — Time-Boundary Scheduling & Cold-Start (this commit)
- ⏳ Plan 5 — Horizontal Sharding
```

If the "Daemons" code block in the README lists the three Plan 3 daemons, update it to include `scheduler:sweep` and the one-shot `boot:converge`:

```markdown
Daemons (for live operation):

```bash
cd control-plane
php artisan outbox:work     # outbox → resolver
php artisan reconciler:work # work-queue → gateway
php artisan scheduler:sweep # scheduled_reconciles → resolver
php artisan audit:flush     # buffered audit → audit_events table

# Run once at pod start to repair drift after a restart:
php artisan boot:converge
```
```

- [ ] **Step 3: Commit + tag**

```bash
git add README.md
git commit -m "docs: mark Plan 4 (Time-Boundary Scheduling & Cold-Start) complete"
git tag plan-4-complete
git log --oneline plan-3-complete..plan-4-complete | wc -l
git log --oneline | head -10
```

Expected: ~9 commits since `plan-3-complete`; tag at HEAD.

---

# Self-Review (executed by plan author)

**1. Spec coverage:**

- §3.6 durable wake-ups consumed — `SchedulerSweeper::tick` (T1) ✔
- §4.5 scheduled cap evaluation at boundary firing — Plan 1's `ScheduledCapStrategy` reads clock at evaluation time; the sweeper triggers ResolveGroupAction which re-runs the strategy. ✔
- §6.6 time-bounded rules fire without external signal — proven by S7 (T6) which calls NO external API between rule creation and the assertion that charger Y reverts ✔
- §8 time-boundary precision < 2 s p99 — `scheduler:sweep` idle poll is 1 s by config; tests use 2 s windows ✔
- §9.4 process restart self-correction — `boot:converge` (T3) ✔
- §S6 — T5 ✔
- §S7 — T6 ✔
- §S10 — T7 ✔

**2. Placeholder scan:** none. Every code block is the actual code to paste.

**3. Type consistency:**
- `SchedulerSweeper::tick(): int` — used in `pumpScheduler` (T4), `S6/S7/S10` tests (T5–T7) via `pumpAllDaemons` ✔
- `WorkQueueRepository::enqueueOrMarkDirty(ChargerId): void` — same signature as Plan 3, used in `BootConverge` (T3) ✔
- `ResolveGroupAction::execute(GroupId): ResolutionReport` — same signature as Plan 3, used in `SchedulerSweeper` (T1) ✔

**4. Scope:** Plan 4 ends with all 10 of spec's §15 acceptance scenarios passing (S1–S10). The system survives process restarts, fires time-bound boundaries autonomously, and has no remaining loose ends from §6.6 or §9.4. ✔

---

## Notes for the implementing engineer

- **`SchedulerSweeper` does NOT signal the work queue directly.** It calls `ResolveGroupAction`, which writes desired_states and signals the work queue if anything changed. This means a scheduled wake-up for a rule whose final state doesn't differ from current desired produces ZERO gateway calls — correct, but maybe surprising on first read.

- **`BootConverge` queues every charger regardless of drift.** A subsequent reconciler tick will be a no-op for chargers whose `applied_state` already matches `desired_state` (TickOutcome::NoOp). The cost is one DB read per charger; the spec accepts this at §12.4.

- **`pumpAllDaemons` runs scheduler BEFORE outbox.** This matters because the scheduler's `ResolveGroupAction` writes to `desired_states` and `charger_work_queue`. If outbox ran first then the scheduler, an outbox event from the scheduler's resolve invocation would be a fresh row that the next pump cycle picks up. Order is scheduler → outbox → reconciler → audit.

- **Real wall-clock waits in S6/S7.** The test windows are 2 seconds. The full acceptance suite goes from ~3 s (Plan 3 only) to ~10–15 s after Plan 4. Acceptable for a CI suite; if you want it faster, the answer is clock mocking — out of scope here.

- **Why no clock mocking despite the cleaner test ergonomics**: Plan 3's `Clock` abstraction is used by the resolver and reconciler for "what's the current time when computing audit timestamps". The scheduler's SQL uses Postgres `now()` directly. Mocking would require either passing a `:now` parameter to the sweep SQL (which complicates the production daemon for test convenience) or some kind of Postgres clock-skew shim (overkill). Real-time tests are simpler and prove the production behavior end-to-end.
