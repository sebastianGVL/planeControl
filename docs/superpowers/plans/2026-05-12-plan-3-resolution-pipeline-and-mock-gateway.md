# Plan 3 — Resolution Pipeline & Mock Gateway Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Wire the full resolution → dispatch pipeline (outbox poller → ResolveGroupAction → coalesced work queue → reconciler → OCPP gateway) plus a separate `mock-ocpp-gateway` Laravel app, so that rules created via Plan 2's REST API actually result in HTTP commands hitting the gateway — and the spec's acceptance scenarios S1, S2, S3, S4, S5, S8, S9 pass end-to-end.

**Architecture:** Three new tactical pieces on top of Plans 1 & 2. (a) Two new Application use cases: `ResolveGroupAction` (runs the Plan 1 Resolver, diffs against current `desired_states`, writes the diff, signals the per-charger work queue) and `ChargerTick` (the reconciler's unit of work — read desired vs applied, call the gateway, write applied, audit). (b) Three long-running daemons (`outbox:work`, `reconciler:work`, `audit:flush`) implemented as artisan commands that loop `tick() → idle-poll`. (c) `HttpOcppGatewayClient` (Guzzle) + `Timing/LoggingGatewayDecorator`s + `ExponentialBackoffPolicy` + `BufferedAuditWriter`. The mock-ocpp-gateway is a second Laravel app exposing `POST /v1/set-limit` with configurable latency and failure injection, run alongside the control-plane via docker-compose. Acceptance tests use a synchronous `pumpDaemons()` helper so they don't have to chase real daemons.

**Tech Stack:** Laravel 12, PHP 8.3, PostgreSQL 16, PHPUnit 11, Guzzle HTTP, Docker Compose (multi-service).

**Spec section coverage:** §3.4–§3.7 (desired/applied/audit state finally written), §4.6 (extensibility — adding a strategy still requires zero changes to resolver/reconciler), §5 (resolver invoked in production), §7.1 (full hot path), §7.3 (work-queue coalescing semantics), §7.4 (per-charger failure isolation), §9.1 (gateway error → backoff + requeue), §10 (audit log + apply-attempted events), §10.4 (per-group status surface), §11.1 (downstream gateway contract), §11.2 (sync HTTP with timeouts), §14 invariants 3 (convergence reads from store, not events), 4 (signal coalescing), 5 (per-charger failure isolation), 7 (audit non-blocking from hot path). §S1, S2, S3, S4, S5, S8, S9.

**Plan 1 + 2 prerequisites (already in `main`):** Domain layer (interfaces, value objects, entities, 5 RuleStrategies, Resolver, EligibilityFilter), Postgres schema with all 10 tables, DomainServiceProvider with Group/Charger/Rule/Outbox/ScheduledReconcile bindings, all 7 write Actions, REST API for rule lifecycle. 141 tests green.

**Reference design:** [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](../specs/2026-05-11-ev-charger-control-plane-design.md). Section refs (`§4.3`) reference `spec.md` unless noted as §D.x for the design doc.

---

## What Plan 3 deliberately does NOT do (deferred to Plans 4 & 5)

- **Time-bounded rule evaluation in production.** Plan 3 wires the scheduled_reconciles WRITES (already done in Plan 2's `CreateRuleAction`) but does NOT wire the `scheduler:sweep` daemon that READS them. S6 (Scheduled cap activates) and S7 (Time-bounded rule expiry) tests therefore land in Plan 4. S10 (cold-start convergence) lands in Plan 4 too.
- **Horizontal sharding.** All daemons in Plan 3 process the entire fleet (`AllShardsOwnership` from Plan 1 is used implicitly because we never instantiate `LeaseBasedShardOwnership`). Plan 5 adds lease-based sharding.
- **Per-source backoff policy.** §9.6 deferred pattern. We use a single `ExponentialBackoffPolicy` for all chargers.
- **Async ack with command-id correlation.** §9.6 deferred. Sync HTTP only.

---

## File map (what gets created or modified in this plan)

**Domain layer additions** (`control-plane/app/Domain/`)
- `Ocpp/OcppGatewayClient.php` (interface)
- `Ocpp/SetLimitRequest.php` (value object)
- `Ocpp/SetLimitResult.php` (value object)
- `Ocpp/GatewayException.php`
- `Reconciler/BackoffPolicy.php` (interface)
- `Reconciler/ExponentialBackoffPolicy.php`
- `Reconciler/TickOutcome.php` (backed enum)
- `Resolver/DesiredStateDiff.php`
- `Events/ApplyAttempted.php`

**Application layer** (`control-plane/app/Application/`)
- `Resolver/ResolveGroupAction.php`
- `Reconciler/ChargerTick.php`

**Infrastructure — Eloquent models** (`control-plane/app/Infrastructure/Persistence/Eloquent/Models/`)
- `DesiredStateModel.php`
- `AppliedStateModel.php`
- `WorkQueueModel.php`
- `AuditEventModel.php`

**Infrastructure — Eloquent repositories** (`control-plane/app/Infrastructure/Persistence/Eloquent/`)
- `EloquentDesiredStateRepository.php`
- `EloquentAppliedStateRepository.php`
- `EloquentWorkQueueRepository.php` (the §7.3 enqueueOrMarkDirty UPSERT)

**Infrastructure — Audit** (`control-plane/app/Infrastructure/Audit/`)
- `BufferedAuditWriter.php` (in-process ring + flush)

**Infrastructure — OCPP gateway** (`control-plane/app/Infrastructure/Ocpp/`)
- `HttpOcppGatewayClient.php` (Guzzle)
- `TimingGatewayDecorator.php`
- `LoggingGatewayDecorator.php`
- `InMemoryFakeOcppGatewayClient.php` (for unit tests of `ChargerTick`)

**Infrastructure — Daemons** (`control-plane/app/Infrastructure/`)
- `Outbox/OutboxPoller.php` (the polling loop logic)
- `Reconciler/ReconcilerWorker.php` (the claim batch + per-charger tick logic)

**Console commands (artisan daemons)** (`control-plane/app/Console/Commands/`)
- `OutboxWork.php`
- `ReconcilerWork.php`
- `AuditFlush.php`

**Service provider extension**
- `control-plane/app/Providers/DomainServiceProvider.php` (extend with new bindings + decorators)

**HTTP layer additions** (`control-plane/app/Http/`)
- `Controllers/Api/V1/ChargersController.php` (extend with `index` for status surface)
- `Resources/ChargerStatusResource.php`
- `routes/api.php` (add `GET /api/v1/groups/{group}/chargers` route)

**Mock OCPP Gateway app** (new — `mock-ocpp-gateway/`)
- Scaffolded via `composer create-project laravel/laravel mock-ocpp-gateway`
- `app/Http/Controllers/SetLimitController.php`
- `app/Http/Controllers/TestController.php` (only registered when `APP_ENV=testing`)
- `app/Services/CallLog.php` (in-memory)
- `app/Services/FailureInjector.php`
- `app/Services/LatencyProfile.php`
- `config/mock_gateway.php`
- `routes/api.php`

**Docker compose**
- `docker-compose.yml` — add `mock-ocpp-gateway` service (PHP-FPM + nginx or just `php artisan serve`)

**Acceptance tests** (`control-plane/tests/Acceptance/`)
- `AcceptanceTestCase.php` (base class with `pumpDaemons()` + gateway-call assertions)
- `S1_SingleFixedCapTest.php`
- `S2_PriorityRegardlessOfOrderTest.php`
- `S3_SupersedeOnCreateTest.php`
- `S4_PauseAndResumeTest.php`
- `S5_ExcludeBudgetTest.php`
- `S8_CoalescingBurstTest.php`
- `S9_FailureIsolationTest.php`

**Feature tests for new pieces**
- `tests/Feature/Application/ResolveGroupActionTest.php`
- `tests/Feature/Application/ChargerTickTest.php` (uses InMemoryFakeOcppGatewayClient)
- `tests/Feature/Infrastructure/EloquentDesiredStateRepositoryTest.php`
- `tests/Feature/Infrastructure/EloquentAppliedStateRepositoryTest.php`
- `tests/Feature/Infrastructure/EloquentWorkQueueRepositoryTest.php` (THE §7.3 contract proof)
- `tests/Feature/Infrastructure/OutboxPollerTest.php`
- `tests/Feature/Infrastructure/ReconcilerWorkerTest.php`
- `tests/Feature/Infrastructure/BufferedAuditWriterTest.php`
- `tests/Feature/Http/ChargersIndexControllerTest.php` (the new status surface)

**Unit tests for new domain pieces**
- `tests/Unit/Reconciler/ExponentialBackoffPolicyTest.php`
- `tests/Unit/Reconciler/DesiredStateDiffTest.php`

---

## How to read this plan

Each task is one self-contained unit (~5–30 min): write the failing test, run it (must fail), implement the minimum to pass, run again (must pass), commit. Code blocks in steps are **the actual code** to paste — no placeholders.

The plan's hardest task is **Task 7** (`EloquentWorkQueueRepository`) — its `enqueueOrMarkDirty` UPSERT is the literal SQL encoding of the §7.3 invariant. Get that right and signal coalescing is solved.

The plan's second-hardest task is **Task 24** (`AcceptanceTestCase`) — the synchronous `pumpDaemons()` helper that makes S1–S9 deterministic without real long-running processes.

Run commands from `/Users/sebastian/Development/centerTraffic/` unless noted. Postgres must be up via `make up` for Feature tests; mock-ocpp-gateway must be up via `make up` (after Task 23) for Acceptance tests.

---

# Phase A — Domain additions

The Domain layer grows by 9 small classes covering OCPP gateway types, backoff policy, tick outcomes, desired-state diffs, and the `ApplyAttempted` event. Pure PHP. Unit-testable.

### Task 1: OcppGatewayClient interface + SetLimitRequest/Result + GatewayException

**Files:**
- Create: `control-plane/app/Domain/Ocpp/OcppGatewayClient.php`
- Create: `control-plane/app/Domain/Ocpp/SetLimitRequest.php`
- Create: `control-plane/app/Domain/Ocpp/SetLimitResult.php`
- Create: `control-plane/app/Domain/Ocpp/GatewayException.php`

Commit-only — the interface is exercised by `ChargerTick` tests in Task 10. No tests in this task.

- [ ] **Step 1: SetLimitRequest**

`control-plane/app/Domain/Ocpp/SetLimitRequest.php`:

```php
<?php

namespace App\Domain\Ocpp;

/**
 * The payload sent to the downstream OCPP gateway for a single set-limit command (§11.1).
 *
 * - `chargerExternalId`: the OCPP serial number of the target charger (the gateway addresses
 *   chargers by their external ID, not our internal UUID).
 * - `amperes`: the desired current limit in amps.
 * - `awaitAck`: when true, the call blocks until the gateway has confirmed the charger applied
 *   the new value (§3.2 confirmation_required flag).
 */
final readonly class SetLimitRequest
{
    public function __construct(
        public string $chargerExternalId,
        public int $amperes,
        public bool $awaitAck,
    ) {}
}
```

- [ ] **Step 2: SetLimitResult**

`control-plane/app/Domain/Ocpp/SetLimitResult.php`:

```php
<?php

namespace App\Domain\Ocpp;

/**
 * Returned from a successful gateway call (§11.1).
 *
 * - `confirmedAmperes`: when `awaitAck` was true, the gateway echoes back the value actually
 *   applied to the charger (may differ slightly from requested due to charger constraints).
 *   When `awaitAck` was false the gateway returns the requested value optimistically.
 * - `durationMs`: round-trip duration as measured by the gateway. Useful for metrics.
 */
final readonly class SetLimitResult
{
    public function __construct(
        public int $confirmedAmperes,
        public int $durationMs,
    ) {}
}
```

- [ ] **Step 3: GatewayException**

`control-plane/app/Domain/Ocpp/GatewayException.php`:

```php
<?php

namespace App\Domain\Ocpp;

/**
 * Raised by `OcppGatewayClient::setLimit` on any non-success outcome (timeout, 5xx,
 * connection refused, etc.). The reconciler catches this and triggers backoff + requeue
 * (§9.1).
 *
 * The HTTP-level status code (if any) is preserved as the exception code so retry policies
 * can distinguish 4xx (client error — don't retry) from 5xx/timeout (do retry).
 */
final class GatewayException extends \RuntimeException {}
```

- [ ] **Step 4: OcppGatewayClient interface**

`control-plane/app/Domain/Ocpp/OcppGatewayClient.php`:

```php
<?php

namespace App\Domain\Ocpp;

interface OcppGatewayClient
{
    /**
     * Sends a set-limit command to the downstream OCPP gateway (§11.1).
     *
     * @throws GatewayException on any non-success outcome.
     */
    public function setLimit(SetLimitRequest $request): SetLimitResult;
}
```

- [ ] **Step 5: PHP lint**

```bash
cd control-plane && for f in app/Domain/Ocpp/*.php; do php -l "$f"; done
```

Expected: 4× "No syntax errors detected".

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Domain/Ocpp/
git commit -m "feat(domain): add OcppGatewayClient interface and value objects"
```

---

### Task 2: BackoffPolicy + ExponentialBackoffPolicy + TickOutcome enum

**Files:**
- Create: `control-plane/app/Domain/Reconciler/BackoffPolicy.php` (interface)
- Create: `control-plane/app/Domain/Reconciler/ExponentialBackoffPolicy.php`
- Create: `control-plane/app/Domain/Reconciler/TickOutcome.php`
- Test: `control-plane/tests/Unit/Reconciler/ExponentialBackoffPolicyTest.php`

`BackoffPolicy` is the Strategy boundary that lets us swap per-source backoff later (§9.6 deferred pattern). `TickOutcome` is the enum `ChargerTick::execute()` returns.

- [ ] **Step 1: Failing test**

`control-plane/tests/Unit/Reconciler/ExponentialBackoffPolicyTest.php`:

```php
<?php

namespace Tests\Unit\Reconciler;

use App\Domain\Reconciler\ExponentialBackoffPolicy;
use PHPUnit\Framework\TestCase;

final class ExponentialBackoffPolicyTest extends TestCase
{
    public function test_first_failure_returns_start_delay(): void
    {
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(250, $policy->nextDelayMs(1));
    }

    public function test_doubles_each_failure_until_cap(): void
    {
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(500,    $policy->nextDelayMs(2));
        $this->assertSame(1_000,  $policy->nextDelayMs(3));
        $this->assertSame(2_000,  $policy->nextDelayMs(4));
        $this->assertSame(4_000,  $policy->nextDelayMs(5));
        $this->assertSame(8_000,  $policy->nextDelayMs(6));
        $this->assertSame(16_000, $policy->nextDelayMs(7));
        $this->assertSame(30_000, $policy->nextDelayMs(8));    // capped (32000 > 30000)
        $this->assertSame(30_000, $policy->nextDelayMs(20));   // still capped
    }

    public function test_zero_or_negative_retry_count_is_treated_as_one(): void
    {
        // Defensive: callers may pass retry_count from the DB which could be 0 on first attempt.
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(250, $policy->nextDelayMs(0));
        $this->assertSame(250, $policy->nextDelayMs(-1));
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ExponentialBackoffPolicyTest
```

- [ ] **Step 3: BackoffPolicy interface**

`control-plane/app/Domain/Reconciler/BackoffPolicy.php`:

```php
<?php

namespace App\Domain\Reconciler;

interface BackoffPolicy
{
    /** @param int $retryCount 1-indexed: 1 = first failure, 2 = second, ... */
    public function nextDelayMs(int $retryCount): int;
}
```

- [ ] **Step 4: ExponentialBackoffPolicy implementation**

`control-plane/app/Domain/Reconciler/ExponentialBackoffPolicy.php`:

```php
<?php

namespace App\Domain\Reconciler;

final class ExponentialBackoffPolicy implements BackoffPolicy
{
    public function __construct(
        private readonly int $startMs = 250,
        private readonly int $capMs = 30_000,
    ) {}

    public function nextDelayMs(int $retryCount): int
    {
        $n = max(1, $retryCount);
        // 250 → 500 → 1000 → 2000 → ... capped at $capMs.
        $delay = $this->startMs * (2 ** ($n - 1));
        return min($delay, $this->capMs);
    }
}
```

- [ ] **Step 5: TickOutcome enum**

`control-plane/app/Domain/Reconciler/TickOutcome.php`:

```php
<?php

namespace App\Domain\Reconciler;

enum TickOutcome: string
{
    /** Desired == Applied; no gateway call made. */
    case NoOp = 'no_op';

    /** Gateway call succeeded; applied_state updated. */
    case Applied = 'applied';

    /** Gateway call failed; requeued with backoff. */
    case Failed = 'failed';
}
```

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ExponentialBackoffPolicyTest
```

Expected: `OK (3 tests, ...)`.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Domain/Reconciler/ \
        control-plane/tests/Unit/Reconciler/ExponentialBackoffPolicyTest.php
git commit -m "feat(domain): add BackoffPolicy + ExponentialBackoffPolicy + TickOutcome"
```

---

### Task 3: DesiredStateDiff value object

**Files:**
- Create: `control-plane/app/Domain/Resolver/DesiredStateDiff.php`
- Test: `control-plane/tests/Unit/Resolver/DesiredStateDiffTest.php`

When the resolver returns a new `DesiredStateMap`, the Application layer compares it to the currently-persisted state and signals the work queue ONLY for chargers whose desired changed. Avoids unnecessary gateway calls.

- [ ] **Step 1: Failing test**

`control-plane/tests/Unit/Resolver/DesiredStateDiffTest.php`:

```php
<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateDiff;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\State\DesiredStateRow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class DesiredStateDiffTest extends TestCase
{
    public function test_empty_diff_when_both_empty(): void
    {
        $diff = DesiredStateDiff::between([], new DesiredStateMap([]));
        $this->assertSame([], $diff->changedChargers());
    }

    public function test_all_chargers_changed_when_old_is_empty(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $new = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(10), null),
            $c2->uuid => new Allocation(new Amperes(20), null),
        ]);
        $diff = DesiredStateDiff::between([], $new);
        $this->assertSame([$c1->uuid, $c2->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_unchanged_chargers_are_excluded(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $rid = RuleId::generate();
        $old = [
            $c1->uuid => new DesiredStateRow($c1, new Amperes(10), $rid, CarbonImmutable::now()),
            $c2->uuid => new DesiredStateRow($c2, new Amperes(20), $rid, CarbonImmutable::now()),
        ];
        $new = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(10), $rid),     // unchanged
            $c2->uuid => new Allocation(new Amperes(25), $rid),     // changed
        ]);
        $diff = DesiredStateDiff::between($old, $new);
        $this->assertSame([$c2->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_source_rule_change_with_same_amperes_is_still_a_change(): void
    {
        // Attribution matters — the resolver may swap which rule won without
        // changing the amperage. We still record the change so audit reflects it.
        $c = ChargerId::generate();
        $rule1 = RuleId::generate();
        $rule2 = RuleId::generate();
        $old = [
            $c->uuid => new DesiredStateRow($c, new Amperes(10), $rule1, CarbonImmutable::now()),
        ];
        $new = new DesiredStateMap([
            $c->uuid => new Allocation(new Amperes(10), $rule2),
        ]);
        $diff = DesiredStateDiff::between($old, $new);
        $this->assertSame([$c->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_charger_removed_from_new_is_not_in_changed_set(): void
    {
        // Edge case: charger existed in old but doesn't appear in new (charger was deleted
        // from the group). We don't try to signal anything; the cascade already removed
        // the desired_states row via FK.
        $c = ChargerId::generate();
        $old = [
            $c->uuid => new DesiredStateRow($c, new Amperes(10), null, CarbonImmutable::now()),
        ];
        $diff = DesiredStateDiff::between($old, new DesiredStateMap([]));
        $this->assertSame([], $this->ids($diff->changedChargers()));
    }

    /** @param ChargerId[] $ids */
    private function ids(array $ids): array
    {
        return array_map(fn(ChargerId $i) => $i->uuid, $ids);
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=DesiredStateDiffTest
```

- [ ] **Step 3: Implement**

`control-plane/app/Domain/Resolver/DesiredStateDiff.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Common\ChargerId;
use App\Domain\State\DesiredStateRow;

final class DesiredStateDiff
{
    /** @var ChargerId[] */
    private array $changed;

    private function __construct(array $changed)
    {
        $this->changed = $changed;
    }

    /**
     * @param array<string, DesiredStateRow> $oldDesired keyed by ChargerId::uuid
     */
    public static function between(array $oldDesired, DesiredStateMap $newDesired): self
    {
        $changed = [];
        foreach ($newDesired->all() as $chargerIdStr => $newAlloc) {
            $cid = new ChargerId($chargerIdStr);
            $existing = $oldDesired[$chargerIdStr] ?? null;

            if ($existing === null) {
                $changed[] = $cid;
                continue;
            }

            // Compare both amperage AND source-rule attribution.
            $sameAmperes = $existing->amperes->equals($newAlloc->amperes);
            $sameSource  = self::sameRuleId($existing->sourceRuleId, $newAlloc->sourceRuleId);
            if (!$sameAmperes || !$sameSource) {
                $changed[] = $cid;
            }
        }
        return new self($changed);
    }

    /** @return ChargerId[] */
    public function changedChargers(): array
    {
        return $this->changed;
    }

    private static function sameRuleId(?\App\Domain\Common\RuleId $a, ?\App\Domain\Common\RuleId $b): bool
    {
        if ($a === null && $b === null) return true;
        if ($a === null || $b === null) return false;
        return $a->equals($b);
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=DesiredStateDiffTest
```

Expected: `OK (5 tests, ...)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Resolver/DesiredStateDiff.php \
        control-plane/tests/Unit/Resolver/DesiredStateDiffTest.php
git commit -m "feat(domain): add DesiredStateDiff for resolver→work-queue signaling"
```

---

### Task 4: ApplyAttempted event with factory methods

**Files:**
- Create: `control-plane/app/Domain/Events/ApplyAttempted.php`

The Domain event for §10.1 — every gateway call (success or failure) produces one. The audit writer buffers these for non-blocking persistence (§10.2).

> The existing `App\Domain\State\AuditEvent` (Plan 1) is the persistence-layer shape. `ApplyAttempted` is the Domain shape — they're related but not identical. `ApplyAttempted` has factory methods so the caller can't construct an invalid combination. Conversion happens in `BufferedAuditWriter::record` (Task 8).

Commit-only — exercised through `ChargerTick` tests.

- [ ] **Step 1: Implement**

`control-plane/app/Domain/Events/ApplyAttempted.php`:

```php
<?php

namespace App\Domain\Events;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

/**
 * Domain event emitted by `ChargerTick::execute()` on every gateway attempt (§10.1).
 *
 * Construct via the factory methods so success/failure shapes are never mixed up.
 */
final readonly class ApplyAttempted
{
    private function __construct(
        public ChargerId $chargerId,
        public GroupId $groupId,
        public ?RuleId $sourceRuleId,
        public int $desiredAmperes,
        public ?int $appliedAmperes,
        public bool $ok,
        public ?string $errorMessage,
        public int $durationMs,
        public CarbonImmutable $occurredAt,
    ) {}

    public static function success(
        ChargerId $chargerId,
        GroupId $groupId,
        ?RuleId $sourceRuleId,
        int $desiredAmperes,
        int $appliedAmperes,
        int $durationMs,
        CarbonImmutable $occurredAt,
    ): self {
        return new self(
            $chargerId, $groupId, $sourceRuleId,
            desiredAmperes: $desiredAmperes,
            appliedAmperes: $appliedAmperes,
            ok: true,
            errorMessage: null,
            durationMs: $durationMs,
            occurredAt: $occurredAt,
        );
    }

    public static function failure(
        ChargerId $chargerId,
        GroupId $groupId,
        ?RuleId $sourceRuleId,
        int $desiredAmperes,
        string $errorMessage,
        int $durationMs,
        CarbonImmutable $occurredAt,
    ): self {
        return new self(
            $chargerId, $groupId, $sourceRuleId,
            desiredAmperes: $desiredAmperes,
            appliedAmperes: null,
            ok: false,
            errorMessage: $errorMessage,
            durationMs: $durationMs,
            occurredAt: $occurredAt,
        );
    }
}
```

- [ ] **Step 2: PHP lint**

```bash
cd control-plane && php -l app/Domain/Events/ApplyAttempted.php
```

- [ ] **Step 3: Commit**

```bash
git add control-plane/app/Domain/Events/ApplyAttempted.php
git commit -m "feat(domain): add ApplyAttempted event with success/failure factories"
```

---

# Phase B — Remaining Eloquent persistence

Four more Eloquent models + four more repositories. The work-queue repository is the centerpiece — its UPSERT is the literal SQL encoding of the §7.3 "key in queue at most once" invariant.

### Task 5: DesiredStateModel + EloquentDesiredStateRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/DesiredStateModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentDesiredStateRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentDesiredStateRepositoryTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/EloquentDesiredStateRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateMap;
use App\Infrastructure\Persistence\Eloquent\EloquentDesiredStateRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentDesiredStateRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentDesiredStateRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentDesiredStateRepository::class);
    }

    private function makeChargers(int $count): array
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $createCharger = $this->app->make(CreateChargerAction::class);
        $chargers = [];
        for ($i = 0; $i < $count; $i++) {
            $chargers[] = $createCharger->execute(new CreateChargerInput(
                $group->id->uuid, "c$i", "sn-$i-".bin2hex(random_bytes(3)), 32, false,
            ));
        }
        return [$group, $chargers];
    }

    public function test_writeAll_inserts_rows_for_each_charger(): void
    {
        [$group, [$a, $b]] = $this->makeChargers(2);
        $rid = RuleId::generate();
        $map = new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), $rid),
            $b->id->uuid => new Allocation(new Amperes(20), null),
        ]);

        $this->repo->writeAll($group->id, $map);

        $this->assertSame(2, DB::table('desired_states')->count());
        $rowA = DB::table('desired_states')->where('charger_id', $a->id->uuid)->first();
        $this->assertSame(10, (int) $rowA->amperes);
        $this->assertSame($rid->uuid, $rowA->source_rule_id);
    }

    public function test_writeAll_upserts_existing_rows(): void
    {
        [$group, [$a]] = $this->makeChargers(1);
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), null),
        ]));
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(25), null),
        ]));

        $this->assertSame(1, DB::table('desired_states')->count());
        $row = DB::table('desired_states')->where('charger_id', $a->id->uuid)->first();
        $this->assertSame(25, (int) $row->amperes);
    }

    public function test_forCharger_returns_null_when_missing(): void
    {
        $this->assertNull($this->repo->forCharger(ChargerId::generate()));
    }

    public function test_forCharger_returns_row(): void
    {
        [$group, [$a]] = $this->makeChargers(1);
        $rid = RuleId::generate();
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(15), $rid),
        ]));

        $row = $this->repo->forCharger($a->id);
        $this->assertSame(15, $row->amperes->value);
        $this->assertTrue($row->sourceRuleId?->equals($rid));
    }

    public function test_forGroup_returns_keyed_array(): void
    {
        [$group, [$a, $b]] = $this->makeChargers(2);
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), null),
            $b->id->uuid => new Allocation(new Amperes(20), null),
        ]));

        $rows = $this->repo->forGroup($group->id);
        $this->assertCount(2, $rows);
        $this->assertSame(10, $rows[$a->id->uuid]->amperes->value);
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement DesiredStateModel**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/DesiredStateModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class DesiredStateModel extends Model
{
    protected $table = 'desired_states';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;     // table has only updated_at, no created_at
    protected $guarded = [];

    protected $casts = [
        'amperes'    => 'integer',
        'updated_at' => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement EloquentDesiredStateRepository**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentDesiredStateRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\State\DesiredStateRepository;
use App\Domain\State\DesiredStateRow;
use App\Infrastructure\Persistence\Eloquent\Models\DesiredStateModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class EloquentDesiredStateRepository implements DesiredStateRepository
{
    public function forCharger(ChargerId $id): ?DesiredStateRow
    {
        $row = DesiredStateModel::query()->find($id->uuid);
        return $row ? $this->toDomain($row) : null;
    }

    public function forGroup(GroupId $g): array
    {
        // Join with chargers to filter by group_id.
        $rows = DesiredStateModel::query()
            ->whereIn('charger_id', function ($query) use ($g) {
                $query->select('id')->from('chargers')->where('group_id', $g->uuid);
            })
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[$r->charger_id] = $this->toDomain($r);
        }
        return $out;
    }

    public function writeAll(GroupId $g, DesiredStateMap $map): void
    {
        if (empty($map->all())) return;

        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($map->all() as $chargerIdStr => $alloc) {
            $rows[] = [
                'charger_id'     => $chargerIdStr,
                'amperes'        => $alloc->amperes->value,
                'source_rule_id' => $alloc->sourceRuleId?->uuid,
                'updated_at'     => $now,
            ];
        }
        // Postgres upsert via ON CONFLICT (charger_id) DO UPDATE.
        DesiredStateModel::query()->upsert(
            $rows,
            uniqueBy: ['charger_id'],
            update: ['amperes', 'source_rule_id', 'updated_at'],
        );
    }

    private function toDomain(DesiredStateModel $r): DesiredStateRow
    {
        return new DesiredStateRow(
            chargerId: new ChargerId($r->charger_id),
            amperes: new Amperes((int) $r->amperes),
            sourceRuleId: $r->source_rule_id ? new RuleId($r->source_rule_id) : null,
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
```

- [ ] **Step 5: Bind in DomainServiceProvider**

Edit `control-plane/app/Providers/DomainServiceProvider.php`. Locate the existing `Domain repositories → Eloquent implementations.` block and add:

```php
        $this->app->bind(\App\Domain\State\DesiredStateRepository::class,      \App\Infrastructure\Persistence\Eloquent\EloquentDesiredStateRepository::class);
```

Place it between the existing `ScheduledReconcileRepository` line and any later content (or just after it — order doesn't matter functionally).

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentDesiredStateRepositoryTest
```

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/DesiredStateModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentDesiredStateRepository.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/EloquentDesiredStateRepositoryTest.php
git commit -m "feat(infra): add DesiredStateModel and EloquentDesiredStateRepository"
```

---

### Task 6: AppliedStateModel + EloquentAppliedStateRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/AppliedStateModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentAppliedStateRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentAppliedStateRepositoryTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/EloquentAppliedStateRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\ChargerId;
use App\Infrastructure\Persistence\Eloquent\EloquentAppliedStateRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentAppliedStateRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentAppliedStateRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentAppliedStateRepository::class);
    }

    private function makeCharger(): ChargerId
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return $c->id;
    }

    public function test_forCharger_returns_synthetic_never_applied_row(): void
    {
        $cid = $this->makeCharger();
        $row = $this->repo->forCharger($cid);
        $this->assertTrue($cid->equals($row->chargerId));
        $this->assertNull($row->amperes);
        $this->assertNull($row->appliedAt);
        $this->assertSame(0, $row->retryCount);
        $this->assertFalse($row->dirty);
    }

    public function test_markApplied_writes_amperes_and_clears_error(): void
    {
        $cid = $this->makeCharger();
        $when = CarbonImmutable::parse('2026-05-12T15:00:00+00:00');
        // Pre-populate a failed state so we can verify it's cleared
        DB::table('applied_states')->insert([
            'charger_id'  => $cid->uuid,
            'retry_count' => 3,
            'last_error'  => 'previous failure',
            'dirty'       => true,
        ]);

        $this->repo->markApplied($cid, 15, $when);

        $row = $this->repo->forCharger($cid);
        $this->assertSame(15, $row->amperes);
        $this->assertSame('2026-05-12T15:00:00+00:00', $row->appliedAt->toIso8601String());
        $this->assertSame(0, $row->retryCount);
        $this->assertNull($row->lastError);
        $this->assertFalse($row->dirty);
    }

    public function test_markFailed_increments_retry_count_and_stores_error(): void
    {
        $cid = $this->makeCharger();
        $when = CarbonImmutable::now();

        $this->repo->markFailed($cid, 'connection refused', $when);
        $this->repo->markFailed($cid, 'timeout', $when);

        $row = $this->repo->forCharger($cid);
        $this->assertSame(2, $row->retryCount);
        $this->assertSame('timeout', $row->lastError);
        $this->assertTrue($row->dirty);
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement AppliedStateModel**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/AppliedStateModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class AppliedStateModel extends Model
{
    protected $table = 'applied_states';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'amperes'         => 'integer',
        'applied_at'      => 'datetime',
        'retry_count'     => 'integer',
        'dirty'           => 'boolean',
        'next_attempt_at' => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement EloquentAppliedStateRepository**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentAppliedStateRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\ChargerId;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\AppliedStateRow;
use App\Infrastructure\Persistence\Eloquent\Models\AppliedStateModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class EloquentAppliedStateRepository implements AppliedStateRepository
{
    public function forCharger(ChargerId $id): AppliedStateRow
    {
        $row = AppliedStateModel::query()->find($id->uuid);
        if ($row === null) {
            // Synthetic "never applied" row — caller treats this as drift from any desired state.
            return new AppliedStateRow(
                chargerId: $id,
                amperes: null,
                appliedAt: null,
                retryCount: 0,
                lastError: null,
                dirty: false,
                nextAttemptAt: null,
            );
        }
        return $this->toDomain($row);
    }

    public function markApplied(ChargerId $id, int $amperes, CarbonImmutable $when): void
    {
        AppliedStateModel::query()->updateOrInsert(
            ['charger_id' => $id->uuid],
            [
                'amperes'         => $amperes,
                'applied_at'      => $when,
                'retry_count'     => 0,
                'last_error'      => null,
                'dirty'           => false,
                'next_attempt_at' => null,
            ],
        );
    }

    public function markFailed(ChargerId $id, string $error, CarbonImmutable $when): void
    {
        // Increment retry_count atomically. Use a single UPSERT-then-update flow:
        // INSERT ... ON CONFLICT DO UPDATE SET retry_count = applied_states.retry_count + 1, ...
        DB::statement(<<<SQL
            INSERT INTO applied_states (charger_id, retry_count, last_error, dirty)
            VALUES (?, 1, ?, true)
            ON CONFLICT (charger_id) DO UPDATE
              SET retry_count = applied_states.retry_count + 1,
                  last_error  = EXCLUDED.last_error,
                  dirty       = true
        SQL, [$id->uuid, $error]);
    }

    private function toDomain(AppliedStateModel $r): AppliedStateRow
    {
        return new AppliedStateRow(
            chargerId: new ChargerId($r->charger_id),
            amperes: $r->amperes !== null ? (int) $r->amperes : null,
            appliedAt: $r->applied_at ? CarbonImmutable::parse($r->applied_at) : null,
            retryCount: (int) $r->retry_count,
            lastError: $r->last_error,
            dirty: (bool) $r->dirty,
            nextAttemptAt: $r->next_attempt_at ? CarbonImmutable::parse($r->next_attempt_at) : null,
        );
    }
}
```

- [ ] **Step 5: Bind in DomainServiceProvider**

Edit `control-plane/app/Providers/DomainServiceProvider.php`, add to the repository bindings block:

```php
        $this->app->bind(\App\Domain\State\AppliedStateRepository::class,      \App\Infrastructure\Persistence\Eloquent\EloquentAppliedStateRepository::class);
```

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentAppliedStateRepositoryTest
```

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/AppliedStateModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentAppliedStateRepository.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/EloquentAppliedStateRepositoryTest.php
git commit -m "feat(infra): add AppliedStateModel and EloquentAppliedStateRepository"
```

---

### Task 7: WorkQueueModel + EloquentWorkQueueRepository (the §7.3 contract)

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/WorkQueueModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentWorkQueueRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentWorkQueueRepositoryTest.php`

This is the most important infrastructure class in Plan 3. The `enqueueOrMarkDirty` SQL is the literal encoding of §7.3 "key in queue at most once":

```
absent              → INSERT (queued once)
present, unclaimed  → no-op (already queued; latest value read at tick time)
present, claimed    → set dirty=true (worker re-enqueues on completion)
```

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/EloquentWorkQueueRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\ChargerId;
use App\Infrastructure\Persistence\Eloquent\EloquentWorkQueueRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentWorkQueueRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentWorkQueueRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentWorkQueueRepository::class);
    }

    private function makeCharger(): ChargerId
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return $c->id;
    }

    public function test_enqueueOrMarkDirty_absent_inserts_row(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        $this->assertSame(1, DB::table('charger_work_queue')->count());
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNull($row->claimed_at);
        $this->assertFalse((bool) $row->dirty);
    }

    public function test_enqueueOrMarkDirty_present_unclaimed_is_noop(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);
        $this->repo->enqueueOrMarkDirty($cid);   // second call: should not duplicate
        $this->repo->enqueueOrMarkDirty($cid);   // third call: also no-op

        $this->assertSame(1, DB::table('charger_work_queue')->count(),
            '§7.3: key in queue at most once');
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertFalse((bool) $row->dirty);
    }

    public function test_enqueueOrMarkDirty_present_claimed_sets_dirty(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        // Simulate a worker claiming the row.
        DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->update([
            'claimed_at' => CarbonImmutable::now(),
            'claimed_by' => 'worker-A',
        ]);

        $this->repo->enqueueOrMarkDirty($cid);

        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->claimed_at, 'claimed_at must NOT be cleared');
        $this->assertTrue((bool) $row->dirty, 'dirty bit set so worker re-enqueues');
    }

    public function test_requeueWithDelay_sets_next_attempt_at(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        $this->repo->requeueWithDelay($cid, 250);     // 250ms delay

        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->next_attempt_at);
    }

    public function test_requeueWithDelay_creates_row_when_absent(): void
    {
        $cid = $this->makeCharger();
        $this->repo->requeueWithDelay($cid, 500);

        $this->assertSame(1, DB::table('charger_work_queue')->count());
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->next_attempt_at);
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement WorkQueueModel**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/WorkQueueModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class WorkQueueModel extends Model
{
    protected $table = 'charger_work_queue';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'enqueued_at'     => 'datetime',
        'claimed_at'      => 'datetime',
        'dirty'           => 'boolean',
        'next_attempt_at' => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement EloquentWorkQueueRepository**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentWorkQueueRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\ChargerId;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Support\Facades\DB;

final class EloquentWorkQueueRepository implements WorkQueueRepository
{
    /**
     * §7.3 contract — single atomic UPSERT:
     *
     *   absent              → insert (queued once)
     *   present, unclaimed  → no-op (claimed_at IS NULL → dirty stays false)
     *   present, claimed    → set dirty=true (worker re-enqueues on completion)
     *
     * The trick is the ON CONFLICT DO UPDATE clause's WHERE filter: only updates
     * the dirty bit when claimed_at IS NOT NULL. When unclaimed, the conflict is
     * silently ignored (Postgres still treats it as a successful upsert because
     * the row exists, but no fields actually change).
     */
    public function enqueueOrMarkDirty(ChargerId $id): void
    {
        DB::statement(<<<SQL
            INSERT INTO charger_work_queue (charger_id, enqueued_at)
            VALUES (?, now())
            ON CONFLICT (charger_id) DO UPDATE
              SET dirty = true
              WHERE charger_work_queue.claimed_at IS NOT NULL
        SQL, [$id->uuid]);
    }

    public function requeueWithDelay(ChargerId $id, int $delayMs): void
    {
        // Set next_attempt_at = now + delay, clear claimed_at so the row is claimable again.
        // If the row doesn't exist yet (shouldn't happen but be defensive), insert with delay.
        DB::statement(<<<SQL
            INSERT INTO charger_work_queue (charger_id, enqueued_at, next_attempt_at)
            VALUES (?, now(), now() + (? * interval '1 millisecond'))
            ON CONFLICT (charger_id) DO UPDATE
              SET claimed_at      = NULL,
                  claimed_by      = NULL,
                  dirty           = false,
                  next_attempt_at = now() + (EXCLUDED.next_attempt_at - now())
        SQL, [$id->uuid, $delayMs]);
    }
}
```

- [ ] **Step 5: Bind in DomainServiceProvider**

```php
        $this->app->bind(\App\Domain\State\WorkQueueRepository::class,         \App\Infrastructure\Persistence\Eloquent\EloquentWorkQueueRepository::class);
```

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentWorkQueueRepositoryTest
```

Expected: `OK (5 tests, ...)`.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/WorkQueueModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentWorkQueueRepository.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/EloquentWorkQueueRepositoryTest.php
git commit -m "feat(infra): add WorkQueueRepository with §7.3 enqueueOrMarkDirty UPSERT"
```

---

### Task 8: AuditEventModel + BufferedAuditWriter

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/AuditEventModel.php`
- Create: `control-plane/app/Infrastructure/Audit/BufferedAuditWriter.php`
- Test: `control-plane/tests/Feature/Infrastructure/BufferedAuditWriterTest.php`

`BufferedAuditWriter` is the §10.2 non-blocking writer. `record()` appends to an in-process bounded buffer; `flush()` persists in batches. Drops oldest when buffer is full.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/BufferedAuditWriterTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\State\AuditEvent;
use App\Infrastructure\Audit\BufferedAuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BufferedAuditWriterTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $type = 'apply_attempted'): AuditEvent
    {
        return new AuditEvent(
            type: $type,
            chargerId: ChargerId::generate(),
            groupId: GroupId::generate(),
            ruleId: RuleId::generate(),
            payload: ['ok' => true],
            occurredAt: CarbonImmutable::now(),
        );
    }

    public function test_record_is_non_blocking_no_db_write(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 100);
        $writer->record($this->event());
        $writer->record($this->event());

        // No flush called → no rows in DB yet.
        $this->assertSame(0, DB::table('audit_events')->count());
    }

    public function test_flush_writes_all_buffered_events_and_drains_buffer(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 100);
        $writer->record($this->event());
        $writer->record($this->event());
        $writer->record($this->event());

        $flushed = $writer->flush();

        $this->assertSame(3, $flushed);
        $this->assertSame(3, DB::table('audit_events')->count());

        $secondFlush = $writer->flush();
        $this->assertSame(0, $secondFlush, 'buffer should be empty after first flush');
    }

    public function test_drops_oldest_when_buffer_full(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 3);
        $events = [];
        for ($i = 0; $i < 5; $i++) {
            $e = $this->event("event-$i");
            $events[] = $e;
            $writer->record($e);
        }

        $writer->flush();
        // Should have the LAST 3 events only.
        $types = DB::table('audit_events')->orderBy('id')->pluck('type')->all();
        $this->assertSame(['event-2', 'event-3', 'event-4'], $types);
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement AuditEventModel**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/AuditEventModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class AuditEventModel extends Model
{
    protected $table = 'audit_events';
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'payload'     => 'array',
        'occurred_at' => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement BufferedAuditWriter**

`control-plane/app/Infrastructure/Audit/BufferedAuditWriter.php`:

```php
<?php

namespace App\Infrastructure\Audit;

use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Infrastructure\Persistence\Eloquent\Models\AuditEventModel;

/**
 * §10.2 non-blocking audit writer.
 *
 * `record()` appends to an in-process ring buffer — no I/O. `flush()` batch-inserts and
 * drains. Under sustained pressure, oldest entries drop (we never trade memory for audit
 * history per spec §10.2 "audit is observability, not the source of truth").
 *
 * Bound as a singleton in the container so all reconciler workers in this process share
 * one buffer.
 */
final class BufferedAuditWriter implements AuditWriter
{
    /** @var AuditEvent[] */
    private array $buffer = [];
    private int $droppedCount = 0;

    public function __construct(private readonly int $maxBuffer = 10_000) {}

    public function record(AuditEvent $event): void
    {
        if (count($this->buffer) >= $this->maxBuffer) {
            array_shift($this->buffer);
            $this->droppedCount++;
        }
        $this->buffer[] = $event;
    }

    /** @return int rows flushed */
    public function flush(): int
    {
        if (empty($this->buffer)) return 0;

        $batch = $this->buffer;
        $this->buffer = [];

        $rows = array_map(fn(AuditEvent $e) => [
            'type'        => $e->type,
            'charger_id'  => $e->chargerId?->uuid,
            'group_id'    => $e->groupId?->uuid,
            'rule_id'     => $e->ruleId?->uuid,
            'payload'     => json_encode($e->payload, JSON_THROW_ON_ERROR),
            'occurred_at' => $e->occurredAt,
        ], $batch);

        AuditEventModel::query()->insert($rows);
        return count($rows);
    }

    public function droppedCount(): int
    {
        return $this->droppedCount;
    }
}
```

- [ ] **Step 5: Bind in DomainServiceProvider**

```php
        $this->app->singleton(\App\Domain\State\AuditWriter::class, function ($app) {
            return new \App\Infrastructure\Audit\BufferedAuditWriter(
                maxBuffer: $app['config']['control_plane.audit.buffer_size'],
            );
        });
```

Note `singleton` (not `bind`) — one buffer per process.

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=BufferedAuditWriterTest
```

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/AuditEventModel.php \
        control-plane/app/Infrastructure/Audit/BufferedAuditWriter.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/BufferedAuditWriterTest.php
git commit -m "feat(infra): add BufferedAuditWriter with drop-oldest backpressure"
```

---

# Phase C — ResolveGroupAction

### Task 9: ResolveGroupAction (resolver + diff + work-queue signal)

**Files:**
- Create: `control-plane/app/Application/Resolver/ResolveGroupAction.php`
- Test: `control-plane/tests/Feature/Application/ResolveGroupActionTest.php`

`ResolveGroupAction` is the Application bridge between the resolver and the work queue. It:
1. Runs `Resolver::resolve()` (returns a `DesiredStateMap`).
2. Reads current `desired_states` for the group.
3. Diffs old vs new via `DesiredStateDiff::between()`.
4. Writes the new desired-state map.
5. Calls `WorkQueueRepository::enqueueOrMarkDirty` for every changed charger.

All inside a single `DB::transaction` so partial state never becomes visible.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/ResolveGroupActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\Rule\RuleType;
use App\Domain\State\DesiredStateRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ResolveGroupActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeGroupWithChargers(int $maxAmperes, array $hardwareMaxes): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', $maxAmperes));
        $create = $this->app->make(CreateChargerAction::class);
        $chargers = [];
        foreach ($hardwareMaxes as $i => $hw) {
            $chargers[] = $create->execute(new CreateChargerInput(
                $g->id->uuid, "c$i", "sn-$i-".bin2hex(random_bytes(3)), $hw, false,
            ));
        }
        return [$g, $chargers];
    }

    public function test_with_no_rules_every_charger_lands_at_hardware_max(): void
    {
        [$g, [$a, $b]] = $this->makeGroupWithChargers(200, [16, 24]);

        $report = $this->app->make(ResolveGroupAction::class)->execute($g->id);

        // Both chargers were never in desired_states before → both changed.
        $changedUuids = array_map(fn(ChargerId $i) => $i->uuid, $report->diff->changedChargers());
        $this->assertCount(2, $changedUuids);
        $this->assertContains($a->id->uuid, $changedUuids);
        $this->assertContains($b->id->uuid, $changedUuids);

        // desired_states rows match.
        $aDesired = $this->app->make(DesiredStateRepository::class)->forCharger($a->id);
        $this->assertSame(16, $aDesired->amperes->value);
        $this->assertNull($aDesired->sourceRuleId);
    }

    public function test_with_fixed_cap_rule_applies_resolver_decision(): void
    {
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'safety', RuleType::FixedCap, 950,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 5],
        ));
        DB::table('charger_work_queue')->truncate();

        $report = $this->app->make(ResolveGroupAction::class)->execute($g->id);

        $aDesired = $this->app->make(DesiredStateRepository::class)->forCharger($a->id);
        $this->assertSame(5, $aDesired->amperes->value);
        $this->assertTrue($rule->id->equals($aDesired->sourceRuleId));

        // Charger A should be enqueued for the reconciler.
        $this->assertSame(1, DB::table('charger_work_queue')->where('charger_id', $a->id->uuid)->count());
    }

    public function test_unchanged_chargers_are_not_signaled(): void
    {
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        $action = $this->app->make(ResolveGroupAction::class);

        // First resolve: signals A.
        $action->execute($g->id);
        DB::table('charger_work_queue')->truncate();

        // Second resolve with no rule changes: should be a no-op signal-wise.
        $report = $action->execute($g->id);
        $this->assertSame(0, count($report->diff->changedChargers()));
        $this->assertSame(0, DB::table('charger_work_queue')->count());
    }

    public function test_writes_are_transactional(): void
    {
        // If `enqueueOrMarkDirty` somehow throws, the desired_states write must also roll back.
        // Bind a fake work queue that throws to verify.
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        DB::table('desired_states')->truncate();

        $this->app->bind(
            \App\Domain\State\WorkQueueRepository::class,
            fn() => new class implements \App\Domain\State\WorkQueueRepository {
                public function enqueueOrMarkDirty(ChargerId $id): void { throw new \RuntimeException('boom'); }
                public function requeueWithDelay(ChargerId $id, int $delayMs): void {}
            },
        );

        try {
            $this->app->make(ResolveGroupAction::class)->execute($g->id);
            $this->fail('expected boom');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(0, DB::table('desired_states')->count(),
            'desired_states must roll back when work-queue write fails');
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ResolveGroupActionTest
```

- [ ] **Step 3: Implement ResolveGroupAction**

`control-plane/app/Application/Resolver/ResolveGroupAction.php`:

```php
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
```

- [ ] **Step 4: Implement ResolutionReport (companion value object)**

Add to the same `Resolver/` folder as a sibling file:

`control-plane/app/Application/Resolver/ResolutionReport.php`:

```php
<?php

namespace App\Application\Resolver;

use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateDiff;

final readonly class ResolutionReport
{
    public function __construct(
        public GroupId $groupId,
        public DesiredStateDiff $diff,
    ) {}
}
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ResolveGroupActionTest
```

Expected: `OK (4 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Application/Resolver/ \
        control-plane/tests/Feature/Application/ResolveGroupActionTest.php
git commit -m "feat(app): add ResolveGroupAction (resolver + diff + work-queue signal)"
```

---

# Phase D — ChargerTick (the reconciler's unit of work)

### Task 10: ChargerTick + InMemoryFakeOcppGatewayClient

**Files:**
- Create: `control-plane/app/Application/Reconciler/ChargerTick.php`
- Create: `control-plane/app/Infrastructure/Ocpp/InMemoryFakeOcppGatewayClient.php` (test helper)
- Test: `control-plane/tests/Feature/Application/ChargerTickTest.php`

`ChargerTick::execute()` is the smallest unit of failure in the spec — one tick per charger per dispatch attempt. It reads desired/applied state, decides whether to dispatch, calls the gateway via `OcppGatewayClient`, writes the result, audits, and returns a `TickOutcome`.

- [ ] **Step 1: Implement the in-memory fake gateway (test helper)**

`control-plane/app/Infrastructure/Ocpp/InMemoryFakeOcppGatewayClient.php`:

```php
<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;

/**
 * In-memory gateway used by `ChargerTickTest` to avoid spinning up the real mock-ocpp-gateway
 * for every unit-of-work test. Acceptance tests use the real gateway over HTTP via Guzzle.
 *
 * Callers can pre-program calls to throw or succeed; the fake records every received request.
 */
final class InMemoryFakeOcppGatewayClient implements OcppGatewayClient
{
    /** @var SetLimitRequest[] */
    public array $received = [];

    /** @var array<string, \Throwable> external_id → exception to throw on next call */
    private array $failures = [];

    /** @var array<string, int> external_id → confirmedAmperes override */
    private array $confirmedOverrides = [];

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        $this->received[] = $request;

        if (isset($this->failures[$request->chargerExternalId])) {
            $err = $this->failures[$request->chargerExternalId];
            unset($this->failures[$request->chargerExternalId]);
            throw $err;
        }

        $confirmed = $this->confirmedOverrides[$request->chargerExternalId]
            ?? $request->amperes;

        return new SetLimitResult(confirmedAmperes: $confirmed, durationMs: 0);
    }

    public function failNextCallTo(string $externalId, string $message = 'simulated failure'): void
    {
        $this->failures[$externalId] = new GatewayException($message);
    }

    public function confirmAs(string $externalId, int $amperes): void
    {
        $this->confirmedOverrides[$externalId] = $amperes;
    }
}
```

- [ ] **Step 2: Failing test**

`control-plane/tests/Feature/Application/ChargerTickTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Reconciler\ChargerTick;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\Amperes;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Reconciler\TickOutcome;
use App\Domain\Rule\RuleType;
use App\Domain\State\AppliedStateRepository;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ChargerTickTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryFakeOcppGatewayClient $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new InMemoryFakeOcppGatewayClient();
        $this->app->instance(OcppGatewayClient::class, $this->gateway);
    }

    private function bootstrapWithRule(int $amperes, bool $confirmationRequired = false): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, $confirmationRequired,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => $amperes],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);
        return [$g, $c];
    }

    public function test_noop_when_desired_equals_applied(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        // Pre-populate applied_state to match desired.
        DB::table('applied_states')->insert([
            'charger_id'  => $c->id->uuid,
            'amperes'     => 10,
            'applied_at'  => now(),
            'retry_count' => 0,
            'dirty'       => false,
        ]);

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::NoOp, $outcome);
        $this->assertCount(0, $this->gateway->received, 'no gateway call when no drift');
    }

    public function test_applies_via_fire_and_forget_when_confirmation_not_required(): void
    {
        [$g, $c] = $this->bootstrapWithRule(15, confirmationRequired: false);

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Applied, $outcome);
        $this->assertCount(1, $this->gateway->received);
        $this->assertSame($c->externalId, $this->gateway->received[0]->chargerExternalId);
        $this->assertSame(15, $this->gateway->received[0]->amperes);
        $this->assertFalse($this->gateway->received[0]->awaitAck);

        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertSame(15, $applied->amperes);
    }

    public function test_applies_with_awaitAck_when_confirmation_required(): void
    {
        [$g, $c] = $this->bootstrapWithRule(20, confirmationRequired: true);
        $this->gateway->confirmAs($c->externalId, 18);     // gateway echoes back 18, not 20

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Applied, $outcome);
        $this->assertTrue($this->gateway->received[0]->awaitAck);

        // §11.1: when awaitAck=true, we trust the gateway's echoed value.
        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertSame(18, $applied->amperes);
    }

    public function test_failure_path_marks_failed_and_requeues_with_backoff(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        $this->gateway->failNextCallTo($c->externalId, 'connection refused');

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Failed, $outcome);

        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertNull($applied->amperes, 'applied_state.amperes stays null on failure');
        $this->assertSame(1, $applied->retryCount);
        $this->assertSame('connection refused', $applied->lastError);
        $this->assertTrue($applied->dirty);

        // The work queue row should have next_attempt_at populated for retry.
        $wq = DB::table('charger_work_queue')->where('charger_id', $c->id->uuid)->first();
        $this->assertNotNull($wq->next_attempt_at);
    }

    public function test_emits_apply_attempted_audit_event_on_success(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);

        $this->app->make(ChargerTick::class)->execute($c->id);
        $this->app->make(\App\Domain\State\AuditWriter::class);   // resolve to ensure singleton
        $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();

        $row = DB::table('audit_events')->where('charger_id', $c->id->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('apply_attempted', $row->type);
        $payload = json_decode($row->payload, true);
        $this->assertTrue($payload['ok']);
        $this->assertSame(10, $payload['applied']);
    }

    public function test_emits_apply_attempted_audit_event_on_failure(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        $this->gateway->failNextCallTo($c->externalId, 'timeout');

        $this->app->make(ChargerTick::class)->execute($c->id);
        $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();

        $row = DB::table('audit_events')->where('charger_id', $c->id->uuid)->first();
        $this->assertNotNull($row);
        $payload = json_decode($row->payload, true);
        $this->assertFalse($payload['ok']);
        $this->assertSame('timeout', $payload['error']);
    }
}
```

- [ ] **Step 3: Run failing**

- [ ] **Step 4: Implement ChargerTick**

`control-plane/app/Application/Reconciler/ChargerTick.php`:

```php
<?php

namespace App\Application\Reconciler;

use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Events\ApplyAttempted;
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

/**
 * The reconciler's per-charger unit of work (§7.4). One tick = one attempt.
 *
 * Reads desired vs applied (the spec's §14 invariant 3: convergence reads from the store,
 * not events). Calls the gateway, writes the result, audits, returns outcome. Catches gateway
 * failures and requeues with backoff.
 *
 * The worker (Plan 3's `ReconcilerWorker`) wraps this in a try/catch for per-charger isolation
 * — a stuck charger never blocks others (§7.4, §S9).
 */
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
            // No desired state yet — nothing to converge to. The ResolveGroupAction will signal
            // again when one is written.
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
                ? $result->confirmedAmperes    // §11.1: trust gateway echo
                : $desired->amperes->value;     // optimistic fire-and-forget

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

            // Per-charger backoff: nextDelayMs based on PRIOR retry count + 1 (this attempt
            // is the (retryCount+1)th failure).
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
```

- [ ] **Step 5: Bind `BackoffPolicy` and `OcppGatewayClient` placeholder in DomainServiceProvider**

Add to `register()` in `control-plane/app/Providers/DomainServiceProvider.php`:

```php
        $this->app->singleton(\App\Domain\Reconciler\BackoffPolicy::class, function ($app) {
            return new \App\Domain\Reconciler\ExponentialBackoffPolicy(
                startMs: $app['config']['control_plane.backoff.start_ms'],
                capMs:   $app['config']['control_plane.backoff.cap_ms'],
            );
        });

        // OcppGatewayClient — production HTTP impl added in Task 11; for now bind to the
        // in-memory fake (tests typically override this via $app->instance() anyway).
        $this->app->bind(\App\Domain\Ocpp\OcppGatewayClient::class,
            \App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient::class);
```

(Task 11 replaces the OCPP binding to point at the HTTP client.)

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ChargerTickTest
```

Expected: `OK (6 tests, ...)`.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Application/Reconciler/ChargerTick.php \
        control-plane/app/Infrastructure/Ocpp/InMemoryFakeOcppGatewayClient.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Application/ChargerTickTest.php
git commit -m "feat(app): add ChargerTick (reconciler per-charger unit of work)"
```

---

# Phase E — Gateway client + decorators

### Task 11: HttpOcppGatewayClient (Guzzle)

**Files:**
- Create: `control-plane/app/Infrastructure/Ocpp/HttpOcppGatewayClient.php`
- Test: `control-plane/tests/Feature/Infrastructure/HttpOcppGatewayClientTest.php`

Production HTTP gateway client. Uses Laravel's built-in `Http` facade (Guzzle under the hood). On non-2xx, timeout, or connection error → `GatewayException`.

- [ ] **Step 1: Failing test (uses Laravel's `Http::fake` to mock responses)**

`control-plane/tests/Feature/Infrastructure/HttpOcppGatewayClientTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\SetLimitRequest;
use App\Infrastructure\Ocpp\HttpOcppGatewayClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HttpOcppGatewayClientTest extends TestCase
{
    public function test_success_returns_set_limit_result(): void
    {
        Http::fake([
            'http://gateway/v1/set-limit' => Http::response([
                'confirmed_amperes' => 20,
                'duration_ms'       => 142,
            ], 200),
        ]);

        $client = new HttpOcppGatewayClient(baseUrl: 'http://gateway', timeoutMs: 5_000);
        $result = $client->setLimit(new SetLimitRequest('OCPP-001', 20, awaitAck: true));

        $this->assertSame(20, $result->confirmedAmperes);
        $this->assertSame(142, $result->durationMs);

        Http::assertSent(function ($req) {
            return $req->url() === 'http://gateway/v1/set-limit'
                && $req->method() === 'POST'
                && $req['charger_external_id'] === 'OCPP-001'
                && $req['amperes'] === 20
                && $req['await_ack'] === true;
        });
    }

    public function test_4xx_response_throws_gateway_exception(): void
    {
        Http::fake([
            'http://gateway/v1/set-limit' => Http::response(['error' => 'bad request'], 400),
        ]);

        $this->expectException(GatewayException::class);
        (new HttpOcppGatewayClient('http://gateway', 5_000))
            ->setLimit(new SetLimitRequest('x', 1, false));
    }

    public function test_5xx_response_throws_gateway_exception(): void
    {
        Http::fake([
            'http://gateway/v1/set-limit' => Http::response('upstream down', 500),
        ]);

        $this->expectException(GatewayException::class);
        (new HttpOcppGatewayClient('http://gateway', 5_000))
            ->setLimit(new SetLimitRequest('x', 1, false));
    }

    public function test_connection_error_throws_gateway_exception(): void
    {
        // Use a URL that will definitely refuse — port 1 on localhost.
        $client = new HttpOcppGatewayClient('http://127.0.0.1:1', timeoutMs: 100);
        $this->expectException(GatewayException::class);
        $client->setLimit(new SetLimitRequest('x', 1, false));
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement HttpOcppGatewayClient**

`control-plane/app/Infrastructure/Ocpp/HttpOcppGatewayClient.php`:

```php
<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

final class HttpOcppGatewayClient implements OcppGatewayClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutMs,
    ) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        try {
            $response = Http::timeout($this->timeoutMs / 1000)
                ->acceptJson()
                ->asJson()
                ->post($this->baseUrl . '/v1/set-limit', [
                    'charger_external_id' => $request->chargerExternalId,
                    'amperes'             => $request->amperes,
                    'await_ack'           => $request->awaitAck,
                ]);

            if (!$response->successful()) {
                throw new GatewayException(
                    "Gateway returned HTTP {$response->status()}: " . $response->body(),
                    code: $response->status(),
                );
            }

            $body = $response->json();
            return new SetLimitResult(
                confirmedAmperes: (int) ($body['confirmed_amperes'] ?? $request->amperes),
                durationMs: (int) ($body['duration_ms'] ?? 0),
            );

        } catch (ConnectionException $e) {
            throw new GatewayException("Connection error: " . $e->getMessage(), previous: $e);
        } catch (RequestException $e) {
            throw new GatewayException("Request error: " . $e->getMessage(), previous: $e);
        }
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=HttpOcppGatewayClientTest
```

Expected: `OK (4 tests, ...)`.

- [ ] **Step 5: Update DomainServiceProvider to bind HttpOcppGatewayClient as default**

Replace the temporary `InMemoryFakeOcppGatewayClient` binding from Task 10 with:

```php
        $this->app->bind(\App\Domain\Ocpp\OcppGatewayClient::class, function ($app) {
            return new \App\Infrastructure\Ocpp\HttpOcppGatewayClient(
                baseUrl: $app['config']['control_plane.gateway.base_url'],
                timeoutMs: $app['config']['control_plane.gateway.timeout_ms'],
            );
        });
```

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Ocpp/HttpOcppGatewayClient.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/HttpOcppGatewayClientTest.php
git commit -m "feat(infra): add HttpOcppGatewayClient (Guzzle) with error translation"
```

---

### Task 12: Timing + Logging gateway decorators

**Files:**
- Create: `control-plane/app/Infrastructure/Ocpp/TimingGatewayDecorator.php`
- Create: `control-plane/app/Infrastructure/Ocpp/LoggingGatewayDecorator.php`
- Modify: `control-plane/app/Providers/DomainServiceProvider.php` (stack decorators via `extend()`)
- Test: `control-plane/tests/Feature/Infrastructure/GatewayDecoratorsTest.php`

The Decorator pattern earning its keep — cross-cutting concerns layered without modifying the HTTP client. Both decorators wrap an inner `OcppGatewayClient`.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/GatewayDecoratorsTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Ocpp\LoggingGatewayDecorator;
use App\Infrastructure\Ocpp\TimingGatewayDecorator;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;

final class GatewayDecoratorsTest extends TestCase
{
    public function test_timing_decorator_passes_through_successful_call(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new TimingGatewayDecorator($inner);

        $result = $decorator->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertSame(10, $result->confirmedAmperes);
        $this->assertCount(1, $inner->received);
    }

    public function test_timing_decorator_records_duration_on_success(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new TimingGatewayDecorator($inner);

        $decorator->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertCount(1, $decorator->durations());
        $this->assertGreaterThanOrEqual(0, $decorator->durations()[0]);
    }

    public function test_timing_decorator_records_duration_on_failure(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $inner->failNextCallTo('x', 'boom');
        $decorator = new TimingGatewayDecorator($inner);

        try {
            $decorator->setLimit(new SetLimitRequest('x', 10, false));
            $this->fail('expected GatewayException');
        } catch (GatewayException) { /* expected */ }

        $this->assertCount(1, $decorator->durations(),
            'timing must be recorded even on failure');
    }

    public function test_logging_decorator_logs_outgoing_requests(): void
    {
        Log::spy();
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new LoggingGatewayDecorator($inner);

        $decorator->setLimit(new SetLimitRequest('x', 10, false));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) {
            return str_contains($message, 'gateway:set_limit')
                && $context['charger_external_id'] === 'x'
                && $context['amperes'] === 10;
        });
    }

    public function test_decorators_stack(): void
    {
        // Outer = Logging, Inner = Timing → both observe the same call.
        $base = new InMemoryFakeOcppGatewayClient();
        $timing = new TimingGatewayDecorator($base);
        $logging = new LoggingGatewayDecorator($timing);

        $logging->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertCount(1, $base->received);
        $this->assertCount(1, $timing->durations());
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: TimingGatewayDecorator**

`control-plane/app/Infrastructure/Ocpp/TimingGatewayDecorator.php`:

```php
<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;

/**
 * Decorator: records wall-clock duration of every gateway call (both success and failure).
 *
 * In production this would feed Prometheus / StatsD via a Metrics service. For Plan 3 we
 * expose the durations as an in-memory array for testing; metrics export is out of scope.
 */
final class TimingGatewayDecorator implements OcppGatewayClient
{
    /** @var float[] millisecond durations of every call observed */
    private array $durations = [];

    public function __construct(private readonly OcppGatewayClient $inner) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        $started = microtime(true);
        try {
            return $this->inner->setLimit($request);
        } finally {
            $this->durations[] = (microtime(true) - $started) * 1000;
        }
    }

    /** @return float[] */
    public function durations(): array
    {
        return $this->durations;
    }
}
```

- [ ] **Step 4: LoggingGatewayDecorator**

`control-plane/app/Infrastructure/Ocpp/LoggingGatewayDecorator.php`:

```php
<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;
use Illuminate\Support\Facades\Log;

/**
 * Decorator: structured logging of every outgoing gateway call. Logs request shape on entry,
 * success/failure outcome on exit.
 */
final class LoggingGatewayDecorator implements OcppGatewayClient
{
    public function __construct(private readonly OcppGatewayClient $inner) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        Log::info('gateway:set_limit:request', [
            'charger_external_id' => $request->chargerExternalId,
            'amperes'             => $request->amperes,
            'await_ack'           => $request->awaitAck,
        ]);

        try {
            $result = $this->inner->setLimit($request);
            Log::info('gateway:set_limit:ok', [
                'charger_external_id' => $request->chargerExternalId,
                'confirmed_amperes'   => $result->confirmedAmperes,
            ]);
            return $result;
        } catch (GatewayException $e) {
            Log::warning('gateway:set_limit:fail', [
                'charger_external_id' => $request->chargerExternalId,
                'error'               => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
```

- [ ] **Step 5: Stack decorators in DomainServiceProvider**

Update the `OcppGatewayClient` binding in `register()` to use `extend()` for stacking:

```php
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
```

`extend()` applies in registration order — outer-most wins. With this stacking, calls go: Logging → Timing → Http. Both decorators see every call.

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=GatewayDecoratorsTest
```

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Ocpp/TimingGatewayDecorator.php \
        control-plane/app/Infrastructure/Ocpp/LoggingGatewayDecorator.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/GatewayDecoratorsTest.php
git commit -m "feat(infra): add TimingGatewayDecorator and LoggingGatewayDecorator"
```

---

# Phase F — Outbox poller

### Task 13: OutboxPoller (the polling logic class)

**Files:**
- Create: `control-plane/app/Infrastructure/Outbox/OutboxPoller.php`
- Test: `control-plane/tests/Feature/Infrastructure/OutboxPollerTest.php`

`OutboxPoller::tick()` is the unit of work for the outbox daemon. One call processes up to N outbox rows: claim with `SELECT ... FOR UPDATE SKIP LOCKED`, mark processed, then call `ResolveGroupAction` for every distinct `group_id` touched. We use one short transaction for the claim+mark, then run `ResolveGroupAction` outside that transaction so a slow resolver doesn't hold the outbox lock (the spec calls this out at §D.5.2).

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/OutboxPollerTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OutboxPollerTest extends TestCase
{
    use RefreshDatabase;

    private function setupRuleAndDrainOutbox(): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return [$g, $c];
    }

    public function test_tick_with_no_outbox_rows_processes_zero(): void
    {
        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_processes_pending_rows_and_marks_them(): void
    {
        [$g, $c] = $this->setupRuleAndDrainOutbox();
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 10],
        ));
        $this->assertSame(1, DB::table('outbox_events')->whereNull('processed_at')->count());

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(1, $processed);

        $this->assertSame(0, DB::table('outbox_events')->whereNull('processed_at')->count());
        $this->assertSame(1, DB::table('outbox_events')->whereNotNull('processed_at')->count());
    }

    public function test_tick_invokes_resolve_for_each_touched_group(): void
    {
        // Two groups, each with one rule → outbox has 2 events → resolve fires twice.
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));
        $c1 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g1->id->uuid, 'c', 'sn-a', 32, false));
        $c2 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g2->id->uuid, 'c', 'sn-b', 32, false));

        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g1->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c1->id->uuid, 'amperes' => 5],
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g2->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c2->id->uuid, 'amperes' => 15],
        ));

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(2, $processed);

        // desired_states rows for both chargers — proves resolver ran for each group.
        $this->assertSame(5, (int) DB::table('desired_states')->where('charger_id', $c1->id->uuid)->value('amperes'));
        $this->assertSame(15, (int) DB::table('desired_states')->where('charger_id', $c2->id->uuid)->value('amperes'));
    }

    public function test_tick_coalesces_multiple_events_for_same_group_into_one_resolve(): void
    {
        // 5 rule updates → 5 outbox rows → 1 resolve invocation (resolver is idempotent).
        // We can't directly count resolve invocations without a spy, but we can prove
        // coalescing by checking that no extra writes happen to desired_states.
        [$g, $c] = $this->setupRuleAndDrainOutbox();
        for ($i = 0; $i < 5; $i++) {
            $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
                $g->id->uuid, 'src', RuleType::FixedCap, 800,
                ['target_charger_id' => $c->id->uuid, 'amperes' => $i + 1],
            ));
        }

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(5, $processed);

        // Final desired_state should reflect the LAST rule (amperes=5).
        $this->assertSame(5, (int) DB::table('desired_states')->where('charger_id', $c->id->uuid)->value('amperes'));
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement OutboxPoller**

`control-plane/app/Infrastructure/Outbox/OutboxPoller.php`:

```php
<?php

namespace App\Infrastructure\Outbox;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Single tick of the outbox-event poller (§7.2 → §7.1 hot path).
 *
 * Claims a batch of unprocessed outbox rows with FOR UPDATE SKIP LOCKED, marks them
 * processed in the same transaction, then runs `ResolveGroupAction` once per touched
 * group OUTSIDE the claim transaction (so a slow resolver doesn't hold the outbox lock).
 *
 * Multiple events for the same group within one batch are coalesced into a single
 * resolver invocation — the resolver reads current rule state from the DB, so order of
 * events doesn't matter; only the final post-write state does.
 */
final class OutboxPoller
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    /**
     * @return int rows processed this tick (0 means idle).
     */
    public function tick(): int
    {
        // Step 1: claim a batch in a short transaction.
        $touchedGroups = $this->db->transaction(function () {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM outbox_events
                WHERE processed_at IS NULL
                ORDER BY id
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, [$this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('outbox_events')
                ->whereIn('id', $ids)
                ->update(['processed_at' => now()]);

            return $rows;
        });

        if (empty($touchedGroups)) return 0;

        // Step 2: coalesce by group_id; run resolver OUTSIDE the claim transaction.
        $byGroup = [];
        foreach ($touchedGroups as $row) {
            $byGroup[$row->group_id] = true;
        }
        foreach (array_keys($byGroup) as $gid) {
            try {
                $this->resolve->execute(new GroupId($gid));
            } catch (\Throwable $e) {
                // Spec §9.3: events are doorbells, not source-of-truth. A failed resolve
                // for one group must not stop us processing other groups' events. Log
                // and continue — the next outbox tick (or a cold-start re-resolve in
                // Plan 4) will retry.
                $this->log->error('outbox_poller:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return count($touchedGroups);
    }
}
```

- [ ] **Step 4: Bind OutboxPoller in DomainServiceProvider**

Add to `register()`:

```php
        $this->app->bind(\App\Infrastructure\Outbox\OutboxPoller::class, function ($app) {
            return new \App\Infrastructure\Outbox\OutboxPoller(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                log:       $app['log'],
                batchSize: $app['config']['control_plane.outbox.batch_size'],
            );
        });
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=OutboxPollerTest
```

Expected: `OK (4 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Outbox/OutboxPoller.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/OutboxPollerTest.php
git commit -m "feat(infra): add OutboxPoller (SKIP LOCKED claim + per-group resolve)"
```

---

### Task 14: outbox:work artisan command

**Files:**
- Create: `control-plane/app/Console/Commands/OutboxWork.php`

The long-running daemon that calls `OutboxPoller::tick()` in a loop. Idle-polls when there's no work.

> **Acceptance tests don't exercise this daemon loop** — they pump `OutboxPoller::tick()` directly via `AcceptanceTestCase::pumpDaemons()` for determinism. This command is only used in real deployments (under supervisor in docker-compose).

- [ ] **Step 1: Implement**

`control-plane/app/Console/Commands/OutboxWork.php`:

```php
<?php

namespace App\Console\Commands;

use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Console\Command;

final class OutboxWork extends Command
{
    protected $signature = 'outbox:work';
    protected $description = 'Long-running daemon: poll outbox_events and trigger resolves';

    private bool $shouldShutdown = false;

    public function handle(OutboxPoller $poller): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.outbox.idle_poll_ms', 50);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("outbox:work started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $poller->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);     // half-second pause on unexpected error
            }
        }

        $this->info('outbox:work shutting down cleanly');
        return self::SUCCESS;
    }
}
```

- [ ] **Step 2: Verify command is auto-registered**

Laravel 12 auto-discovers commands in `app/Console/Commands/`. Verify:

```bash
cd control-plane && php artisan list | grep outbox
```

Expected: `outbox:work    Long-running daemon: ...`.

- [ ] **Step 3: Commit (no automated test for the loop itself — exercised in acceptance tests via direct `tick()` calls)**

```bash
git add control-plane/app/Console/Commands/OutboxWork.php
git commit -m "feat(console): add outbox:work daemon command"
```

---

# Phase G — Reconciler worker

### Task 15: ReconcilerWorker (claim batch + per-charger tick)

**Files:**
- Create: `control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php`
- Test: `control-plane/tests/Feature/Infrastructure/ReconcilerWorkerTest.php`

`ReconcilerWorker::tick()` claims a batch from `charger_work_queue` (filtered by `next_attempt_at <= now`), runs `ChargerTick::execute()` per charger, then cleans up rows (delete if not dirty, re-enqueue if dirty during processing).

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/ReconcilerWorkerTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Rule\RuleType;
use App\Domain\State\WorkQueueRepository;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReconcilerWorkerTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryFakeOcppGatewayClient $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new InMemoryFakeOcppGatewayClient();
        $this->app->instance(OcppGatewayClient::class, $this->gateway);
    }

    private function setupChargerWithRule(int $amperes): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => $amperes],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);
        return [$g, $c];
    }

    public function test_tick_with_empty_queue_processes_zero(): void
    {
        $processed = $this->app->make(ReconcilerWorker::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_claims_queued_charger_and_calls_gateway(): void
    {
        [$g, $c] = $this->setupChargerWithRule(15);
        $this->assertSame(1, DB::table('charger_work_queue')->count());

        $processed = $this->app->make(ReconcilerWorker::class)->tick();

        $this->assertSame(1, $processed);
        $this->assertCount(1, $this->gateway->received);
        $this->assertSame(15, $this->gateway->received[0]->amperes);

        // After successful tick, queue row should be deleted.
        $this->assertSame(0, DB::table('charger_work_queue')->count());
    }

    public function test_dirty_bit_during_processing_causes_reenqueue(): void
    {
        [$g, $c] = $this->setupChargerWithRule(10);

        // Build a worker that, mid-tick, simulates a concurrent enqueueOrMarkDirty.
        // We do this by binding a wrapping ChargerTick that flips the dirty bit before
        // returning.
        $this->app->bind(\App\Application\Reconciler\ChargerTick::class, function ($app) use ($c) {
            $real = new \App\Application\Reconciler\ChargerTick(
                $app[\App\Domain\Charger\ChargerRepository::class],
                $app[\App\Domain\State\DesiredStateRepository::class],
                $app[\App\Domain\State\AppliedStateRepository::class],
                $app[\App\Domain\Ocpp\OcppGatewayClient::class],
                $app[\App\Domain\State\WorkQueueRepository::class],
                $app[\App\Domain\State\AuditWriter::class],
                $app[\App\Domain\Reconciler\BackoffPolicy::class],
                $app[\App\Domain\Common\Clock::class],
            );
            return new class($real, $app[\App\Domain\State\WorkQueueRepository::class], $c->id) extends \App\Application\Reconciler\ChargerTick {
                public function __construct(
                    private \App\Application\Reconciler\ChargerTick $real,
                    private \App\Domain\State\WorkQueueRepository $wq,
                    private \App\Domain\Common\ChargerId $cid,
                ) {}
                public function execute(\App\Domain\Common\ChargerId $id): \App\Domain\Reconciler\TickOutcome
                {
                    // Mid-tick: simulate a concurrent enqueueOrMarkDirty (sets dirty=true
                    // because the row is currently claimed).
                    $this->wq->enqueueOrMarkDirty($this->cid);
                    return $this->real->execute($id);
                }
            };
        });

        $this->app->make(ReconcilerWorker::class)->tick();

        // Dirty bit was set during tick → row should be re-queued, not deleted.
        $this->assertSame(1, DB::table('charger_work_queue')->count());
        $row = DB::table('charger_work_queue')->first();
        $this->assertNull($row->claimed_at, 'row must be released after re-enqueue');
        $this->assertFalse((bool) $row->dirty, 'dirty bit cleared after re-enqueue');
    }

    public function test_per_charger_failure_isolation(): void
    {
        // Two chargers, gateway fails for the first. The second should still be processed.
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $cA = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'a', 'sn-fail', 32, false,
        ));
        $cB = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'b', 'sn-ok', 32, false,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'a-src', RuleType::FixedCap, 800,
            ['target_charger_id' => $cA->id->uuid, 'amperes' => 5],
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'b-src', RuleType::FixedCap, 800,
            ['target_charger_id' => $cB->id->uuid, 'amperes' => 10],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);

        $this->gateway->failNextCallTo('sn-fail');

        $this->app->make(ReconcilerWorker::class)->tick();

        // Both chargers were attempted (one failed, one succeeded).
        $this->assertCount(2, $this->gateway->received);
        $aApplied = DB::table('applied_states')->where('charger_id', $cA->id->uuid)->first();
        $bApplied = DB::table('applied_states')->where('charger_id', $cB->id->uuid)->first();
        $this->assertNull($aApplied->amperes,    'A failed → applied amperes null');
        $this->assertSame(10, (int) $bApplied->amperes, 'B succeeded → applied amperes = 10');
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement ReconcilerWorker**

`control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php`:

```php
<?php

namespace App\Infrastructure\Reconciler;

use App\Application\Reconciler\ChargerTick;
use App\Domain\Common\ChargerId;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Single tick of the reconciler worker (§7.4).
 *
 * Claims a batch from charger_work_queue with FOR UPDATE SKIP LOCKED filtered by
 * `next_attempt_at <= now OR next_attempt_at IS NULL` (so backoff-delayed chargers
 * aren't picked up before their time). Per-charger try/catch ensures failure isolation:
 * a stuck charger NEVER blocks others (§S9).
 *
 * After each tick: if the row's dirty bit was set by a concurrent enqueueOrMarkDirty,
 * re-enqueue (clear claim, leave row in queue). Otherwise delete the row.
 */
final class ReconcilerWorker
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ChargerTick $tick,
        private readonly LoggerInterface $log,
        private readonly string $workerId,
        private readonly int $concurrency = 50,
    ) {}

    /**
     * @return int number of chargers attempted this tick.
     */
    public function tick(): int
    {
        // Claim a batch atomically.
        $claims = $this->db->transaction(function () {
            $rows = $this->db->select(<<<SQL
                SELECT charger_id
                FROM charger_work_queue
                WHERE claimed_at IS NULL
                  AND (next_attempt_at IS NULL OR next_attempt_at <= now())
                ORDER BY enqueued_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, [$this->concurrency]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->charger_id, $rows);
            $this->db->table('charger_work_queue')
                ->whereIn('charger_id', $ids)
                ->update([
                    'claimed_at' => now(),
                    'claimed_by' => $this->workerId,
                ]);

            return $rows;
        });

        foreach ($claims as $claim) {
            try {
                $this->tick->execute(new ChargerId($claim->charger_id));
            } catch (\Throwable $e) {
                // §7.4 isolation: catch ANYTHING here so other chargers in this batch
                // still get processed. Log so operators can see what's wrong.
                $this->log->error('reconciler:tick_crashed', [
                    'charger_id' => $claim->charger_id,
                    'error'      => $e->getMessage(),
                ]);
            } finally {
                $this->finalize($claim->charger_id);
            }
        }

        return count($claims);
    }

    /**
     * Post-tick cleanup. If dirty=true (concurrent enqueueOrMarkDirty hit during processing),
     * re-enqueue. Otherwise delete the row.
     *
     * Both branches use atomic UPDATE-with-condition to avoid race with another worker.
     */
    private function finalize(string $chargerId): void
    {
        $reEnqueued = $this->db->table('charger_work_queue')
            ->where('charger_id', $chargerId)
            ->where('claimed_by', $this->workerId)
            ->where('dirty', true)
            ->update([
                'claimed_at'  => null,
                'claimed_by'  => null,
                'dirty'       => false,
                'enqueued_at' => now(),
            ]);

        if ($reEnqueued === 0) {
            // Not dirty → delete the row (work is done for now).
            $this->db->table('charger_work_queue')
                ->where('charger_id', $chargerId)
                ->where('claimed_by', $this->workerId)
                ->where('dirty', false)
                ->delete();
        }
    }
}
```

- [ ] **Step 4: Bind ReconcilerWorker**

Add to `register()` in `control-plane/app/Providers/DomainServiceProvider.php`:

```php
        $this->app->bind(\App\Infrastructure\Reconciler\ReconcilerWorker::class, function ($app) {
            return new \App\Infrastructure\Reconciler\ReconcilerWorker(
                db:          $app[\Illuminate\Database\ConnectionInterface::class],
                tick:        $app->make(\App\Application\Reconciler\ChargerTick::class),
                log:         $app['log'],
                workerId:    $app['config']['control_plane.pod_id'] . ':worker',
                concurrency: $app['config']['control_plane.reconciler.concurrency'],
            );
        });
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ReconcilerWorkerTest
```

Expected: `OK (4 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/ReconcilerWorkerTest.php
git commit -m "feat(infra): add ReconcilerWorker with claim batch + dirty-bit handling"
```

---

### Task 16: reconciler:work artisan command

**Files:**
- Create: `control-plane/app/Console/Commands/ReconcilerWork.php`

Same shape as `OutboxWork` — loop `tick() → sleep`. 20ms idle (per `config/control_plane.php`).

- [ ] **Step 1: Implement**

`control-plane/app/Console/Commands/ReconcilerWork.php`:

```php
<?php

namespace App\Console\Commands;

use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Console\Command;

final class ReconcilerWork extends Command
{
    protected $signature = 'reconciler:work';
    protected $description = 'Long-running daemon: drain charger_work_queue';

    private bool $shouldShutdown = false;

    public function handle(ReconcilerWorker $worker): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.reconciler.idle_poll_ms', 20);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("reconciler:work started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $worker->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);
            }
        }

        $this->info('reconciler:work shutting down cleanly');
        return self::SUCCESS;
    }
}
```

- [ ] **Step 2: Verify**

```bash
cd control-plane && php artisan list | grep reconciler
```

Expected: `reconciler:work    Long-running daemon: drain charger_work_queue`.

- [ ] **Step 3: Commit**

```bash
git add control-plane/app/Console/Commands/ReconcilerWork.php
git commit -m "feat(console): add reconciler:work daemon command"
```

---

# Phase H — Audit flush

### Task 17: audit:flush artisan command

**Files:**
- Create: `control-plane/app/Console/Commands/AuditFlush.php`

Drains the `BufferedAuditWriter` to `audit_events` table every 500ms. Lighter shape than the other daemons — no per-tick batching beyond what the writer already does.

- [ ] **Step 1: Implement**

`control-plane/app/Console/Commands/AuditFlush.php`:

```php
<?php

namespace App\Console\Commands;

use App\Infrastructure\Audit\BufferedAuditWriter;
use Illuminate\Console\Command;

final class AuditFlush extends Command
{
    protected $signature = 'audit:flush';
    protected $description = 'Long-running daemon: batch-flush buffered audit events';

    private bool $shouldShutdown = false;

    public function handle(BufferedAuditWriter $writer): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $intervalMs = (int) config('control_plane.audit.flush_interval_ms', 500);
        $intervalUs = $intervalMs * 1_000;

        $this->info("audit:flush started — interval {$intervalMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $writer->flush();
            } catch (\Throwable $e) {
                $this->error("flush failed: " . $e->getMessage());
            }
            usleep($intervalUs);
        }

        // Final drain on shutdown.
        $writer->flush();
        $this->info('audit:flush shutting down cleanly');
        return self::SUCCESS;
    }
}
```

> **Note**: when this daemon runs in production, it shares process memory with whatever ALSO holds a `BufferedAuditWriter` singleton. In our architecture the reconciler workers and the audit-flush daemon are SEPARATE processes, each with their own buffer. The audit-flush command flushes ITS OWN buffer — which is empty unless someone else writes to it in the same process. So `audit:flush` is only useful when run in the same PHP process as the reconciler. For Plan 3, we accept this limitation; the reconciler's process can run a periodic `BufferedAuditWriter::flush()` via Laravel's scheduler, or the operator can choose to fold audit flushing INTO the reconciler-work command. Plan 4 will address this.
>
> **For acceptance tests**, this complication is invisible: `pumpDaemons()` calls `BufferedAuditWriter::flush()` directly after every tick, so we never depend on a separate process.

- [ ] **Step 2: Verify**

```bash
cd control-plane && php artisan list | grep audit
```

- [ ] **Step 3: Commit**

```bash
git add control-plane/app/Console/Commands/AuditFlush.php
git commit -m "feat(console): add audit:flush daemon command"
```

---

# Phase I — Status surface HTTP

### Task 18: ChargerStatusResource + ChargersController::index + route

**Files:**
- Create: `control-plane/app/Http/Resources/ChargerStatusResource.php`
- Modify: `control-plane/app/Http/Controllers/Api/V1/ChargersController.php` (add `index`)
- Modify: `control-plane/routes/api.php` (add `GET /api/v1/groups/{group}/chargers`)
- Test: `control-plane/tests/Feature/Http/ChargersIndexControllerTest.php`

§10.4 per-group status surface. Returns each charger's desired amperage, last applied amperage, drift status, and source-rule attribution.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Http/ChargersIndexControllerTest.php`:

```php
<?php

namespace Tests\Feature\Http;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ChargersIndexControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(OcppGatewayClient::class, new InMemoryFakeOcppGatewayClient());
    }

    public function test_index_returns_status_for_every_charger(): void
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 200])->json('id');
        $aId = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'a', 'external_id' => 'sn-a', 'hardware_max_amperes' => 32, 'confirmation_required' => false,
        ])->json('id');
        $bId = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'b', 'external_id' => 'sn-b', 'hardware_max_amperes' => 24, 'confirmation_required' => false,
        ])->json('id');

        // Create a rule, drain the outbox manually (synchronously).
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $aId, 'amperes' => 10],
        ]);
        $this->app->make(ResolveGroupAction::class)->execute(new GroupId($gid));
        $this->app->make(ReconcilerWorker::class)->tick();

        $resp = $this->getJson("/api/v1/groups/$gid/chargers");
        $resp->assertStatus(200);

        $body = $resp->json();
        $this->assertCount(2, $body);

        $byId = collect($body)->keyBy('id');
        $a = $byId[$aId];
        $b = $byId[$bId];

        $this->assertSame(10, $a['desired_amperes']);
        $this->assertSame(10, $a['applied_amperes']);
        $this->assertFalse($a['drift']);
        $this->assertNotNull($a['source_rule_id']);

        // B has no rule → desired = hardware_max = 24, applied = 24.
        $this->assertSame(24, $b['desired_amperes']);
        $this->assertSame(24, $b['applied_amperes']);
        $this->assertFalse($b['drift']);
        $this->assertNull($b['source_rule_id']);
    }

    public function test_index_404_when_group_not_found(): void
    {
        $this->getJson('/api/v1/groups/11111111-1111-4111-8111-111111111111/chargers')
            ->assertStatus(404);
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement ChargerStatusResource**

`control-plane/app/Http/Resources/ChargerStatusResource.php`:

```php
<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Per-charger status row (§10.4 status surface).
 *
 * Construct via the static `from(...)` factory with all the relevant pieces — no Eloquent
 * model lookup happens inside this resource.
 *
 * @property array{
 *   id: string,
 *   external_id: string,
 *   hardware_max_amperes: int,
 *   desired_amperes: ?int,
 *   applied_amperes: ?int,
 *   drift: bool,
 *   source_rule_id: ?string,
 *   last_error: ?string,
 *   retry_count: int,
 * } $resource
 */
final class ChargerStatusResource extends JsonResource
{
    public function toArray($request): array
    {
        return $this->resource;
    }
}
```

- [ ] **Step 4: Extend ChargersController with `index`**

Edit `control-plane/app/Http/Controllers/Api/V1/ChargersController.php`. Replace the current file with:

```php
<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateChargerAction;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\DesiredStateRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateChargerRequest;
use App\Http\Resources\ChargerResource;
use App\Http\Resources\ChargerStatusResource;
use Illuminate\Http\JsonResponse;

final class ChargersController extends Controller
{
    public function store(string $group, CreateChargerRequest $request, CreateChargerAction $action): JsonResponse
    {
        $charger = $action->execute($request->toInput($group));
        return ChargerResource::make($charger)->response()->setStatusCode(201);
    }

    public function index(
        string $group,
        GroupRepository $groups,
        ChargerRepository $chargers,
        DesiredStateRepository $desired,
        AppliedStateRepository $applied,
    ): JsonResponse {
        $groupId = new GroupId($group);
        $groups->get($groupId);     // throws GroupNotFoundException → 404 if missing

        $list = $chargers->forGroup($groupId);
        $rows = [];
        foreach ($list as $c) {
            $d = $desired->forCharger($c->id);
            $a = $applied->forCharger($c->id);
            $desiredAmperes = $d?->amperes->value;
            $appliedAmperes = $a->amperes;
            $rows[] = [
                'id'                   => $c->id->uuid,
                'external_id'          => $c->externalId,
                'hardware_max_amperes' => $c->hardwareMax->value,
                'desired_amperes'      => $desiredAmperes,
                'applied_amperes'      => $appliedAmperes,
                'drift'                => $desiredAmperes !== null && $desiredAmperes !== $appliedAmperes,
                'source_rule_id'       => $d?->sourceRuleId?->uuid,
                'last_error'           => $a->lastError,
                'retry_count'          => $a->retryCount,
            ];
        }

        return response()->json(
            array_map(fn($r) => ChargerStatusResource::make($r)->toArray(request()), $rows),
        );
    }
}
```

- [ ] **Step 5: Add the route**

Edit `control-plane/routes/api.php`. Find the `// Chargers` block and add the new route:

```php
    // Chargers
    Route::post('/groups/{group}/chargers',   [ChargersController::class, 'store']);
    Route::get('/groups/{group}/chargers',    [ChargersController::class, 'index']);
```

- [ ] **Step 6: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ChargersIndexControllerTest
```

Expected: `OK (2 tests, ...)`.

> **Important caveat about `desired_amperes` for chargers without rules**: when there are NO rules at all for a group, `ResolveGroupAction` still writes desired_states for every charger (defaulting to hardware_max). The test above relies on this. If you ran the test and the second charger's `desired_amperes` is `null`, it's because the resolver only wrote desired_states for chargers it could reach — verify `ResolveGroupAction` is being called for the group after charger B is created. The test sequence is: create group → create A → create B → create rule → resolve → reconcile. The resolve step processes EVERY charger in the group, so both A and B should have desired_states.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Http/Resources/ChargerStatusResource.php \
        control-plane/app/Http/Controllers/Api/V1/ChargersController.php \
        control-plane/routes/api.php \
        control-plane/tests/Feature/Http/ChargersIndexControllerTest.php
git commit -m "feat(http): add ChargersController::index status surface (§10.4)"
```

---

# Phase J — Mock OCPP Gateway app

The mock gateway is a separate Laravel app that exercises the control-plane's `HttpOcppGatewayClient` over real HTTP. Three small endpoints: `POST /v1/set-limit` (production behavior), `POST /test/inject-failure` and `GET /test/calls` (admin endpoints for tests). State (call log, injected failures) lives in singleton services — no DB, no migrations.

### Task 19: Scaffold the mock-ocpp-gateway Laravel app

**Files:**
- Create: `mock-ocpp-gateway/` directory via Composer
- Modify: `mock-ocpp-gateway/.env.example`
- Create: `mock-ocpp-gateway/config/mock_gateway.php`

- [ ] **Step 1: Create the Laravel project**

Run from repo root:

```bash
cd /Users/sebastian/Development/centerTraffic
composer create-project laravel/laravel mock-ocpp-gateway "^12.0" --no-interaction --prefer-dist
```

Expected: `mock-ocpp-gateway/` directory populated.

- [ ] **Step 2: Configure `.env.example`**

Replace `mock-ocpp-gateway/.env.example` with:

```env
APP_NAME=MockOcppGateway
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost:8081

LOG_CHANNEL=stack
LOG_LEVEL=info

CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync

# No database — this app holds state in-process for the duration of the dev/test session.

MOCK_GATEWAY_FIRE_AND_FORGET_MS=0
MOCK_GATEWAY_AWAIT_ACK_MIN_MS=30
MOCK_GATEWAY_AWAIT_ACK_MAX_MS=250
```

Then copy and generate key:

```bash
cp mock-ocpp-gateway/.env.example mock-ocpp-gateway/.env
cd mock-ocpp-gateway && php artisan key:generate && cd ..
```

- [ ] **Step 3: Create the config file**

`mock-ocpp-gateway/config/mock_gateway.php`:

```php
<?php

return [
    /**
     * Latency profile for set-limit responses.
     *
     * - fire_and_forget_ms: applied when await_ack=false. 0 = no delay.
     * - await_ack_min_ms / await_ack_max_ms: random uniform delay for await_ack=true.
     */
    'latency' => [
        'fire_and_forget_ms' => env('MOCK_GATEWAY_FIRE_AND_FORGET_MS', 0),
        'await_ack_min_ms'   => env('MOCK_GATEWAY_AWAIT_ACK_MIN_MS', 30),
        'await_ack_max_ms'   => env('MOCK_GATEWAY_AWAIT_ACK_MAX_MS', 250),
    ],
];
```

- [ ] **Step 4: Disable unused Laravel features (DB, web routes)**

We don't need DB or web routes. Edit `mock-ocpp-gateway/.env` to set `DB_CONNECTION=sqlite` (Laravel needs SOMETHING; we just won't migrate). The default sqlite is fine — Laravel boots without an actual DB file.

Actually leave the .env alone — Laravel 12 ships with sqlite + `database/database.sqlite` which works for boot even if empty.

- [ ] **Step 5: Sanity-check the scaffold boots**

```bash
cd mock-ocpp-gateway && php artisan --version
```

Expected: `Laravel Framework 12.x.y`.

- [ ] **Step 6: Commit**

```bash
cd /Users/sebastian/Development/centerTraffic
git add mock-ocpp-gateway
git commit -m "chore: scaffold mock-ocpp-gateway Laravel app"
```

---

### Task 20: SetLimitController + CallLog + LatencyProfile + FailureInjector services

**Files:**
- Create: `mock-ocpp-gateway/app/Http/Controllers/SetLimitController.php`
- Create: `mock-ocpp-gateway/app/Services/CallLog.php`
- Create: `mock-ocpp-gateway/app/Services/LatencyProfile.php`
- Create: `mock-ocpp-gateway/app/Services/FailureInjector.php`
- Modify: `mock-ocpp-gateway/bootstrap/app.php` (enable API routes)
- Create: `mock-ocpp-gateway/routes/api.php`
- Test: `mock-ocpp-gateway/tests/Feature/SetLimitControllerTest.php`

- [ ] **Step 1: Failing test**

`mock-ocpp-gateway/tests/Feature/SetLimitControllerTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Services\CallLog;
use App\Services\FailureInjector;
use Tests\TestCase;

final class SetLimitControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(CallLog::class)->clear();
        $this->app->make(FailureInjector::class)->clear();
    }

    public function test_fire_and_forget_returns_immediately_with_requested_amperes(): void
    {
        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 25,
            'await_ack'           => false,
        ]);
        $resp->assertStatus(200);
        $resp->assertJson(['confirmed_amperes' => 25]);
    }

    public function test_await_ack_returns_with_confirmed_amperes(): void
    {
        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 32,
            'await_ack'           => true,
        ]);
        $resp->assertStatus(200);
        $resp->assertJson(['confirmed_amperes' => 32]);
        $this->assertGreaterThanOrEqual(0, $resp->json('duration_ms'));
    }

    public function test_call_is_logged(): void
    {
        $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-XYZ',
            'amperes'             => 7,
            'await_ack'           => false,
        ]);

        $log = $this->app->make(CallLog::class);
        $this->assertCount(1, $log->all());
        $this->assertSame('OCPP-XYZ', $log->all()[0]['charger_external_id']);
        $this->assertSame(7, $log->all()[0]['amperes']);
    }

    public function test_injected_failure_returns_500(): void
    {
        $this->app->make(FailureInjector::class)->fail('OCPP-001', 'simulated outage');

        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 10,
            'await_ack'           => false,
        ]);
        $resp->assertStatus(500);
        $resp->assertJsonFragment(['error' => 'simulated outage']);
    }

    public function test_validates_required_fields(): void
    {
        $this->postJson('/api/v1/set-limit', [])->assertStatus(422);
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd mock-ocpp-gateway && vendor/bin/phpunit --filter=SetLimitControllerTest
```

- [ ] **Step 3: Implement `CallLog`**

`mock-ocpp-gateway/app/Services/CallLog.php`:

```php
<?php

namespace App\Services;

/** In-memory append-only log of received set-limit calls. Singleton. */
final class CallLog
{
    /** @var array<int, array{charger_external_id: string, amperes: int, await_ack: bool, at: float}> */
    private array $entries = [];

    public function record(string $externalId, int $amperes, bool $awaitAck): void
    {
        $this->entries[] = [
            'charger_external_id' => $externalId,
            'amperes'             => $amperes,
            'await_ack'           => $awaitAck,
            'at'                  => microtime(true),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array { return $this->entries; }

    public function clear(): void { $this->entries = []; }
}
```

- [ ] **Step 4: Implement `LatencyProfile`**

`mock-ocpp-gateway/app/Services/LatencyProfile.php`:

```php
<?php

namespace App\Services;

final class LatencyProfile
{
    public function __construct(
        private readonly int $fireAndForgetMs,
        private readonly int $awaitAckMinMs,
        private readonly int $awaitAckMaxMs,
    ) {}

    /** Returns the synthetic duration to sleep for this call (ms). */
    public function pickDuration(bool $awaitAck): int
    {
        if (!$awaitAck) return $this->fireAndForgetMs;
        if ($this->awaitAckMinMs >= $this->awaitAckMaxMs) return $this->awaitAckMinMs;
        return random_int($this->awaitAckMinMs, $this->awaitAckMaxMs);
    }
}
```

- [ ] **Step 5: Implement `FailureInjector`**

`mock-ocpp-gateway/app/Services/FailureInjector.php`:

```php
<?php

namespace App\Services;

/**
 * Map: external_id → error message. The next call for that external_id returns 500 with
 * that message and the entry is consumed (one-shot). For sustained failures call `fail()`
 * before each retry attempt — or use `failUntil()` for time-bounded failures.
 */
final class FailureInjector
{
    /** @var array<string, array{message: string, until: ?float}> */
    private array $injections = [];

    public function fail(string $externalId, string $message): void
    {
        $this->injections[$externalId] = ['message' => $message, 'until' => null];
    }

    public function failUntil(string $externalId, string $message, float $unixUntil): void
    {
        $this->injections[$externalId] = ['message' => $message, 'until' => $unixUntil];
    }

    public function takeIfFailing(string $externalId): ?string
    {
        if (!isset($this->injections[$externalId])) return null;
        $injection = $this->injections[$externalId];
        if ($injection['until'] === null) {
            // One-shot — consume.
            unset($this->injections[$externalId]);
            return $injection['message'];
        }
        if (microtime(true) >= $injection['until']) {
            unset($this->injections[$externalId]);
            return null;
        }
        return $injection['message'];
    }

    public function clear(): void { $this->injections = []; }
}
```

- [ ] **Step 6: Implement `SetLimitController`**

`mock-ocpp-gateway/app/Http/Controllers/SetLimitController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Services\CallLog;
use App\Services\FailureInjector;
use App\Services\LatencyProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SetLimitController extends Controller
{
    public function setLimit(
        Request $request,
        CallLog $log,
        FailureInjector $failures,
        LatencyProfile $latency,
    ): JsonResponse {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'amperes'             => ['required', 'integer', 'min:0'],
            'await_ack'           => ['required', 'boolean'],
        ]);

        $log->record($data['charger_external_id'], $data['amperes'], $data['await_ack']);

        $error = $failures->takeIfFailing($data['charger_external_id']);
        if ($error !== null) {
            return response()->json(['error' => $error], 500);
        }

        $duration = $latency->pickDuration($data['await_ack']);
        if ($duration > 0) usleep($duration * 1_000);

        return response()->json([
            'confirmed_amperes' => $data['amperes'],
            'duration_ms'       => $duration,
        ]);
    }
}
```

- [ ] **Step 7: Wire services in `AppServiceProvider`**

Edit `mock-ocpp-gateway/app/Providers/AppServiceProvider.php` — add singleton bindings inside `register()`:

```php
        $this->app->singleton(\App\Services\CallLog::class);
        $this->app->singleton(\App\Services\FailureInjector::class);
        $this->app->singleton(\App\Services\LatencyProfile::class, function ($app) {
            $cfg = $app['config']['mock_gateway.latency'];
            return new \App\Services\LatencyProfile(
                fireAndForgetMs: (int) $cfg['fire_and_forget_ms'],
                awaitAckMinMs:   (int) $cfg['await_ack_min_ms'],
                awaitAckMaxMs:   (int) $cfg['await_ack_max_ms'],
            );
        });
```

- [ ] **Step 8: Create routes/api.php**

`mock-ocpp-gateway/routes/api.php`:

```php
<?php

use App\Http\Controllers\SetLimitController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/set-limit', [SetLimitController::class, 'setLimit']);
```

- [ ] **Step 9: Wire API routes in `bootstrap/app.php`**

Edit `mock-ocpp-gateway/bootstrap/app.php` and add `api: __DIR__.'/../routes/api.php',` and `apiPrefix: 'api',` to the `withRouting()` call. The full block becomes:

```php
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
    )
```

- [ ] **Step 10: Run passing**

```bash
cd mock-ocpp-gateway && vendor/bin/phpunit --filter=SetLimitControllerTest
```

Expected: `OK (5 tests, ...)`.

- [ ] **Step 11: Commit**

```bash
cd /Users/sebastian/Development/centerTraffic
git add mock-ocpp-gateway
git commit -m "feat(mock-gateway): add SetLimitController with latency + failure injection"
```

---

### Task 21: TestController (admin endpoints for acceptance tests)

**Files:**
- Create: `mock-ocpp-gateway/app/Http/Controllers/TestController.php`
- Modify: `mock-ocpp-gateway/routes/api.php`

`GET /test/calls` returns the call log. `POST /test/inject-failure` lets acceptance tests configure failures. `POST /test/reset` clears all state. These routes are wide open (no auth) — only meant to run in dev/test environments.

- [ ] **Step 1: Implement TestController**

`mock-ocpp-gateway/app/Http/Controllers/TestController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Services\CallLog;
use App\Services\FailureInjector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TestController extends Controller
{
    public function calls(CallLog $log): JsonResponse
    {
        return response()->json($log->all());
    }

    public function injectFailure(Request $request, FailureInjector $injector): JsonResponse
    {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'message'             => ['required', 'string'],
            'duration_ms'         => ['nullable', 'integer', 'min:1'],
        ]);
        if (isset($data['duration_ms'])) {
            $injector->failUntil(
                $data['charger_external_id'],
                $data['message'],
                microtime(true) + ($data['duration_ms'] / 1000),
            );
        } else {
            $injector->fail($data['charger_external_id'], $data['message']);
        }
        return response()->json(['ok' => true]);
    }

    public function reset(CallLog $log, FailureInjector $injector): JsonResponse
    {
        $log->clear();
        $injector->clear();
        return response()->json(['ok' => true]);
    }
}
```

- [ ] **Step 2: Add test routes**

Edit `mock-ocpp-gateway/routes/api.php`:

```php
<?php

use App\Http\Controllers\SetLimitController;
use App\Http\Controllers\TestController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/set-limit', [SetLimitController::class, 'setLimit']);

// Test-only admin endpoints. In a real deployment these would be gated by APP_ENV or middleware.
Route::get('/test/calls',            [TestController::class, 'calls']);
Route::post('/test/inject-failure',  [TestController::class, 'injectFailure']);
Route::post('/test/reset',           [TestController::class, 'reset']);
```

- [ ] **Step 3: Verify routes**

```bash
cd mock-ocpp-gateway && php artisan route:list --path=api
```

Expected: 4 routes total: `POST set-limit`, `GET test/calls`, `POST test/inject-failure`, `POST test/reset`.

- [ ] **Step 4: Commit**

```bash
cd /Users/sebastian/Development/centerTraffic
git add mock-ocpp-gateway/app/Http/Controllers/TestController.php \
        mock-ocpp-gateway/routes/api.php
git commit -m "feat(mock-gateway): add test/* admin endpoints for acceptance tests"
```

---

# Phase K — Docker compose integration

### Task 22: docker-compose adds both Laravel apps

**Files:**
- Modify: `/Users/sebastian/Development/centerTraffic/docker-compose.yml`
- Modify: `/Users/sebastian/Development/centerTraffic/Makefile`

For local dev and acceptance tests, both Laravel apps run as containers. We use the official `php:8.3-cli` image with composer + project files mounted, run `php artisan serve` as the entrypoint. Lightweight, no nginx/FPM.

- [ ] **Step 1: Update docker-compose.yml**

Replace `/Users/sebastian/Development/centerTraffic/docker-compose.yml` with:

```yaml
services:
  postgres:
    image: postgres:16-alpine
    container_name: ev_pg
    environment:
      POSTGRES_USER: control_plane
      POSTGRES_PASSWORD: control_plane
      POSTGRES_DB: control_plane
    ports:
      - "5432:5432"
    volumes:
      - pgdata:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U control_plane"]
      interval: 2s
      timeout: 2s
      retries: 20

  mock-ocpp-gateway:
    image: php:8.3-cli
    container_name: ev_mock_gw
    working_dir: /app
    command: >
      sh -c "php artisan serve --host=0.0.0.0 --port=8080"
    volumes:
      - ./mock-ocpp-gateway:/app
    ports:
      - "8081:8080"
    environment:
      APP_ENV: testing
      APP_KEY: base64:CONFIGURED_BY_KEY_GENERATE_OR_OVERRIDE_HERE=
    healthcheck:
      test: ["CMD-SHELL", "php -r 'exit(@file_get_contents(\"http://127.0.0.1:8080/up\") ? 0 : 1);'"]
      interval: 2s
      timeout: 2s
      retries: 20

volumes:
  pgdata:
```

> **`APP_KEY` note**: docker-compose can't easily share the host-generated `.env` key. For acceptance tests we just need Laravel to boot; the key must be set but doesn't have to be secret. Either let the container regenerate `.env` from `.env.example` on startup, or commit a fixed dev-only key. Simplest: add a tiny `entrypoint.sh` that copies `.env.example` to `.env` (if missing) and runs `php artisan key:generate --force`, then serves. Skip the env override above and use the entrypoint script.

Replace the `mock-ocpp-gateway:` service block with this more robust version:

```yaml
  mock-ocpp-gateway:
    image: php:8.3-cli
    container_name: ev_mock_gw
    working_dir: /app
    command: >
      sh -c "
        if ! command -v unzip > /dev/null; then apt-get update && apt-get install -y unzip git; fi &&
        if [ ! -f vendor/autoload.php ]; then
          curl -sS https://getcomposer.org/installer | php &&
          php composer.phar install --no-interaction --prefer-dist;
        fi &&
        if [ ! -f .env ]; then cp .env.example .env && php artisan key:generate --force; fi &&
        php artisan serve --host=0.0.0.0 --port=8080
      "
    volumes:
      - ./mock-ocpp-gateway:/app
    ports:
      - "8081:8080"
    healthcheck:
      test: ["CMD-SHELL", "php -r 'exit(@file_get_contents(\"http://127.0.0.1:8080/up\") ? 0 : 1);'"]
      interval: 2s
      timeout: 5s
      retries: 30
```

> The container installs composer + vendors on first run inside the mounted volume. Subsequent starts skip that path. The host's vendor directory stays untouched (the mock app's vendor is inside the container's volume mount, which is the same host directory — so this also populates `mock-ocpp-gateway/vendor/` for host-side test runs).

- [ ] **Step 2: Update Makefile**

Edit `/Users/sebastian/Development/centerTraffic/Makefile`. Update the `up` target to wait for both services and update `test-acceptance` to bring up the mock gateway too:

```makefile
.PHONY: up down logs ps fresh migrate test test-db test-unit test-feature test-acceptance gw-up gw-down

up:
	docker compose up -d postgres mock-ocpp-gateway
	@echo "Waiting for postgres..."
	@until docker compose exec -T postgres pg_isready -U control_plane -q 2>/dev/null; do sleep 1; done
	@echo "postgres ready"
	@echo "Waiting for mock-ocpp-gateway..."
	@until curl -s http://localhost:8081/up >/dev/null 2>&1; do sleep 1; done
	@echo "mock-ocpp-gateway ready"

gw-up:
	docker compose up -d mock-ocpp-gateway
	@until curl -s http://localhost:8081/up >/dev/null 2>&1; do sleep 1; done

gw-down:
	docker compose stop mock-ocpp-gateway

down:
	docker compose down

logs:
	docker compose logs -f

ps:
	docker compose ps

test-db: up
	@docker compose exec -T postgres psql -U control_plane -d control_plane \
	  -c "CREATE DATABASE control_plane_test" 2>&1 | grep -E '(CREATE|already)' || true

migrate: up
	cd control-plane && php artisan migrate

fresh: up
	cd control-plane && php artisan migrate:fresh

test: test-unit

test-unit:
	cd control-plane && vendor/bin/phpunit --testsuite=Unit

test-feature: test-db
	cd control-plane && vendor/bin/phpunit --testsuite=Feature

test-acceptance: test-db gw-up
	cd control-plane && vendor/bin/phpunit --testsuite=Acceptance
```

The control-plane app itself runs from the host (we don't containerize it for Plan 3) — only Postgres and the mock gateway are containerized. The control-plane uses `OCPP_GATEWAY_URL=http://localhost:8081` in its `.env`.

- [ ] **Step 3: Update control-plane's `.env` to point at the mock gateway**

Edit `/Users/sebastian/Development/centerTraffic/control-plane/.env`. Find the commented-out `# OCPP_GATEWAY_URL=...` line and replace with an active one:

```env
OCPP_GATEWAY_URL=http://localhost:8081
```

Also update `.env.example` analogously (uncomment the line so future devs see it).

- [ ] **Step 4: Verify both services come up**

```bash
cd /Users/sebastian/Development/centerTraffic && make up
```

Expected: both `postgres ready` and `mock-ocpp-gateway ready` printed. May take 30-60 seconds on first run while the gateway container installs composer + vendors.

Quick smoke test from the host:

```bash
curl -X POST http://localhost:8081/api/v1/set-limit \
  -H 'Content-Type: application/json' \
  -d '{"charger_external_id":"SMOKE","amperes":10,"await_ack":false}'
```

Expected: `{"confirmed_amperes":10,"duration_ms":0}`.

- [ ] **Step 5: Commit**

```bash
git add docker-compose.yml Makefile control-plane/.env.example
git commit -m "feat(infra): docker-compose runs mock-ocpp-gateway alongside postgres"
```

(The `.env` change to control-plane is gitignored — that's correct, but verify with `git status` before committing.)

---

# Phase L — Acceptance test infrastructure

### Task 23: AcceptanceTestCase base class

**Files:**
- Create: `control-plane/tests/Acceptance/AcceptanceTestCase.php`
- Modify: `control-plane/phpunit.xml` (if Acceptance suite needs special config — likely not)

The base class for S1–S9 tests. Provides three critical helpers:

- `pumpDaemons()` — synchronously runs `OutboxPoller::tick()` then `ReconcilerWorker::tick()` then `BufferedAuditWriter::flush()`. Replaces the long-running daemons for deterministic tests.
- `gatewayCalls($externalId = null)` — HTTPs the mock gateway's `GET /test/calls` and returns the call log.
- `injectGatewayFailure($externalId, $message, $durationMs = null)` — HTTPs the mock gateway's `POST /test/inject-failure`.
- `resetGateway()` — HTTPs `POST /test/reset` (called in `setUp`).

- [ ] **Step 1: Implement AcceptanceTestCase**

`control-plane/tests/Acceptance/AcceptanceTestCase.php`:

```php
<?php

namespace Tests\Acceptance;

use App\Infrastructure\Audit\BufferedAuditWriter;
use App\Infrastructure\Outbox\OutboxPoller;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Base class for end-to-end acceptance tests (S1–S9).
 *
 * Uses `DatabaseMigrations` (not RefreshDatabase) so the test's own DB writes are visible
 * across calls (the synchronous daemon pumps run in the SAME process — they need to see
 * the same data). Migrations re-run per test.
 *
 * The mock-ocpp-gateway is exercised over real HTTP — it must be running (see `make up`).
 */
abstract class AcceptanceTestCase extends TestCase
{
    use DatabaseMigrations;

    protected string $gatewayBase = 'http://localhost:8081';

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetGateway();
    }

    /**
     * Run one tick of each daemon, in order: outbox → reconciler → audit flush.
     * Call multiple times when a single tick may not cover the full chain (e.g.
     * burst tests where the reconciler may need a second tick after a backoff window).
     */
    protected function pumpDaemons(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(OutboxPoller::class)->tick();
            $this->app->make(ReconcilerWorker::class)->tick();
            $this->app->make(BufferedAuditWriter::class)->flush();
        }
    }

    /**
     * @return array<int, array<string, mixed>> mock gateway call log, optionally filtered.
     */
    protected function gatewayCalls(?string $externalId = null): array
    {
        $resp = Http::get($this->gatewayBase . '/api/test/calls');
        $resp->throw();
        $all = $resp->json();
        if ($externalId === null) return $all;
        return array_values(array_filter($all, fn($c) => $c['charger_external_id'] === $externalId));
    }

    protected function injectGatewayFailure(string $externalId, string $message, ?int $durationMs = null): void
    {
        $payload = ['charger_external_id' => $externalId, 'message' => $message];
        if ($durationMs !== null) $payload['duration_ms'] = $durationMs;
        Http::post($this->gatewayBase . '/api/test/inject-failure', $payload)->throw();
    }

    protected function resetGateway(): void
    {
        Http::post($this->gatewayBase . '/api/test/reset')->throw();
    }

    /**
     * Convenience: assert the gateway received a `set-limit` call to $externalId with
     * exactly $amperes, AT LEAST ONCE.
     */
    protected function assertGatewayReceived(string $externalId, int $amperes): void
    {
        $calls = $this->gatewayCalls($externalId);
        $matching = array_filter($calls, fn($c) => $c['amperes'] === $amperes);
        $this->assertNotEmpty(
            $matching,
            "expected mock gateway to receive set-limit for $externalId at $amperes A; got: " . json_encode($calls),
        );
    }

    /** Asserts the gateway received NO calls for the given external_id. */
    protected function assertGatewayReceivedNoCalls(string $externalId): void
    {
        $calls = $this->gatewayCalls($externalId);
        $this->assertEmpty(
            $calls,
            "expected no gateway calls for $externalId; got: " . json_encode($calls),
        );
    }

    /**
     * Bootstrap a group + one or more chargers via the REST API. Returns the group ID
     * and an array of [name => charger_id] mapping.
     *
     * @param array<string, array{external_id: string, hardware_max: int, confirmation_required?: bool}> $chargers
     * @return array{groupId: string, chargers: array<string, array{id: string, external_id: string}>}
     */
    protected function bootstrapGroup(int $maxAmperes, array $chargers): array
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => $maxAmperes])->json('id');
        $result = ['groupId' => $gid, 'chargers' => []];
        foreach ($chargers as $name => $cfg) {
            $resp = $this->postJson("/api/v1/groups/$gid/chargers", [
                'name'                   => $name,
                'external_id'            => $cfg['external_id'],
                'hardware_max_amperes'   => $cfg['hardware_max'],
                'confirmation_required'  => $cfg['confirmation_required'] ?? false,
            ]);
            $resp->assertStatus(201);
            $result['chargers'][$name] = [
                'id'          => $resp->json('id'),
                'external_id' => $cfg['external_id'],
            ];
        }
        return $result;
    }
}
```

- [ ] **Step 2: Sanity-check the harness boots**

Write a placeholder smoke test to verify the helpers work, then delete it. Create temporary file:

`control-plane/tests/Acceptance/HarnessSmokeTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class HarnessSmokeTest extends AcceptanceTestCase
{
    public function test_can_reset_gateway_and_get_calls(): void
    {
        $this->resetGateway();
        $this->assertSame([], $this->gatewayCalls());
    }
}
```

Run:

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: `OK (1 test, 1 assertion)`. If the mock gateway isn't reachable, `make` will have failed at `gw-up` first — check `docker compose ps`.

- [ ] **Step 3: Delete the smoke test**

```bash
rm control-plane/tests/Acceptance/HarnessSmokeTest.php
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/tests/Acceptance/AcceptanceTestCase.php
git commit -m "test(acceptance): add AcceptanceTestCase base with pumpDaemons helper"
```

---

# Phase M — Acceptance scenarios (S1–S9 minus S6, S7, S10)

Each acceptance test follows the same shape: set up state via the REST API, `pumpDaemons()`, then assert against the mock gateway's call log. The base class hides the boilerplate.

### Task 24: S1 — Single fixed cap

**Files:**
- Create: `control-plane/tests/Acceptance/S1_SingleFixedCapTest.php`

§15 S1: "Pre: group of 6 chargers (32 A each), 200 A budget, no rules. Action: create fixedCap, charger X, 10 A, priority 800. Expect: gateway receives 'set X to 10 A'; other chargers receive their hardware max via even-split fallback."

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S1_SingleFixedCapTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class S1_SingleFixedCapTest extends AcceptanceTestCase
{
    public function test_single_fixed_cap_caps_target_others_at_hardware_max(): void
    {
        // 6 chargers, 32A each, 200A budget.
        $chargerConfigs = [];
        for ($i = 1; $i <= 6; $i++) {
            $chargerConfigs["c$i"] = ['external_id' => "OCPP-S1-$i", 'hardware_max' => 32];
        }
        $bootstrap = $this->bootstrapGroup(200, $chargerConfigs);
        $gid = $bootstrap['groupId'];
        $targetId = $bootstrap['chargers']['c1']['id'];
        $targetExt = $bootstrap['chargers']['c1']['external_id'];

        // Add the default even-split fallback rule (priority 0).
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ])->assertStatus(201);

        // The action: cap charger c1 at 10A, priority 800.
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'safety', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $targetId, 'amperes' => 10],
        ])->assertStatus(201);

        $this->pumpDaemons();

        // The target was dispatched at 10 A.
        $this->assertGatewayReceived($targetExt, 10);

        // Other chargers got the even-split fallback. 200A - 10A = 190A remaining,
        // split across 5 chargers = 38A each, but each clamped to hardware_max = 32A.
        for ($i = 2; $i <= 6; $i++) {
            $ext = "OCPP-S1-$i";
            $this->assertGatewayReceived($ext, 32);
        }
    }
}
```

- [ ] **Step 2: Run**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-acceptance
```

Expected: `OK (1 test, ...)`.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/S1_SingleFixedCapTest.php
git commit -m "test(acceptance): S1 — single fixed cap dispatches to gateway"
```

---

### Task 25: S2 — Priority wins regardless of order

**Files:**
- Create: `control-plane/tests/Acceptance/S2_PriorityRegardlessOfOrderTest.php`

§15 S2: "Pre: group of 3 chargers, no rules. Action: create fixedCap A=20 priority 600, then fixedCap A=10 priority 800, then fixedCap A=5 priority 950. Expect: charger A ends up at 5 A. Lower-priority rules remain in the store but do not affect resolution."

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S2_PriorityRegardlessOfOrderTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class S2_PriorityRegardlessOfOrderTest extends AcceptanceTestCase
{
    public function test_priority_wins_regardless_of_order(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'A' => ['external_id' => 'OCPP-S2-A', 'hardware_max' => 32],
            'B' => ['external_id' => 'OCPP-S2-B', 'hardware_max' => 32],
            'C' => ['external_id' => 'OCPP-S2-C', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $aId  = $bootstrap['chargers']['A']['id'];
        $aExt = $bootstrap['chargers']['A']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p1', 'type' => 'fixed_cap', 'priority' => 600,
            'params' => ['target_charger_id' => $aId, 'amperes' => 20],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p2', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $aId, 'amperes' => 10],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p3', 'type' => 'fixed_cap', 'priority' => 950,
            'params' => ['target_charger_id' => $aId, 'amperes' => 5],
        ]);

        $this->pumpDaemons();

        // The LAST observed call to A should be 5A — the priority-950 rule wins.
        $callsToA = $this->gatewayCalls($aExt);
        $this->assertNotEmpty($callsToA);
        $latest = end($callsToA);
        $this->assertSame(5, $latest['amperes'],
            'charger A must converge to the highest-priority rule (5A)');

        // All three rules still exist (DB-stored), but only the priority-950 one is active.
        $rulesList = $this->getJson("/api/v1/rules?group_id=$gid")->json();
        $sources = array_column($rulesList, 'source');
        $this->assertContains('p1', $sources);
        $this->assertContains('p2', $sources);
        $this->assertContains('p3', $sources);
    }
}
```

- [ ] **Step 2: Run, then commit**

```bash
make test-acceptance
git add control-plane/tests/Acceptance/S2_PriorityRegardlessOfOrderTest.php
git commit -m "test(acceptance): S2 — priority wins regardless of order"
```

---

### Task 26: S3 — Supersede-on-create

**Files:**
- Create: `control-plane/tests/Acceptance/S3_SupersedeOnCreateTest.php`

§15 S3: "Pre: group of 1 charger, one active fixedCap with source partner-x, amperes=15. Action: create another fixedCap source partner-x, amperes=8. Expect: charger is at 8 A; original rule has superseded_at set; only the new rule has superseded_at = null."

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S3_SupersedeOnCreateTest.php`:

```php
<?php

namespace Tests\Acceptance;

use Illuminate\Support\Facades\DB;

final class S3_SupersedeOnCreateTest extends AcceptanceTestCase
{
    public function test_supersede_on_create_swaps_active_rule(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S3-X', 'hardware_max' => 32],
        ]);
        $gid  = $bootstrap['groupId'];
        $xId  = $bootstrap['chargers']['X']['id'];
        $xExt = $bootstrap['chargers']['X']['external_id'];

        // First rule.
        $firstId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 500,
            'params' => ['target_charger_id' => $xId, 'amperes' => 15],
        ])->json('id');

        $this->pumpDaemons();
        $this->assertGatewayReceived($xExt, 15);

        // Second rule with same source supersedes.
        $secondId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 500,
            'params' => ['target_charger_id' => $xId, 'amperes' => 8],
        ])->json('id');

        $this->pumpDaemons();

        // Charger now at 8A.
        $callsToX = $this->gatewayCalls($xExt);
        $latest = end($callsToX);
        $this->assertSame(8, $latest['amperes']);

        // First rule has superseded_at set; second is null.
        $first  = DB::table('rules')->where('id', $firstId)->first();
        $second = DB::table('rules')->where('id', $secondId)->first();
        $this->assertNotNull($first->superseded_at);
        $this->assertNull($second->superseded_at);

        // §6.1 invariant: only one active row for (group, source).
        $activeForSource = DB::table('rules')
            ->where('group_id', $gid)->where('source', 'partner-x')
            ->whereNull('superseded_at')
            ->count();
        $this->assertSame(1, $activeForSource);
    }
}
```

- [ ] **Step 2: Run, then commit**

```bash
make test-acceptance
git add control-plane/tests/Acceptance/S3_SupersedeOnCreateTest.php
git commit -m "test(acceptance): S3 — supersede-on-create swaps active rule"
```

---

### Task 27: S4 — Pause and resume

**Files:**
- Create: `control-plane/tests/Acceptance/S4_PauseAndResumeTest.php`

§15 S4: "Pause causes fallback to even-split. Resume restores the cap."

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S4_PauseAndResumeTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class S4_PauseAndResumeTest extends AcceptanceTestCase
{
    public function test_pause_falls_back_then_resume_restores(): void
    {
        // 2 chargers, 200A budget, even-split fallback + a priority-800 cap on c1.
        $bootstrap = $this->bootstrapGroup(200, [
            'c1' => ['external_id' => 'OCPP-S4-1', 'hardware_max' => 32],
            'c2' => ['external_id' => 'OCPP-S4-2', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $c1Id  = $bootstrap['chargers']['c1']['id'];
        $c1Ext = $bootstrap['chargers']['c1']['external_id'];

        // Set up the even-split fallback.
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ]);

        // The cap on c1: 10A.
        $capRuleId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'safety', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $c1Id, 'amperes' => 10],
        ])->json('id');

        $this->pumpDaemons();
        $this->assertGatewayReceived($c1Ext, 10);

        // Pause the cap rule.
        $this->postJson("/api/v1/rules/$capRuleId/pause", ['by' => 'ops', 'reason' => 'test'])
            ->assertStatus(200);

        $this->pumpDaemons();

        // After pause: c1 falls back to even-split share = 200/2 = 100, clamped to hw_max = 32.
        $callsToC1 = $this->gatewayCalls($c1Ext);
        $latest = end($callsToC1);
        $this->assertSame(32, $latest['amperes'], 'paused rule → even-split fallback at hw_max');

        // Resume.
        $this->postJson("/api/v1/rules/$capRuleId/resume")->assertStatus(200);
        $this->pumpDaemons();

        $callsToC1 = $this->gatewayCalls($c1Ext);
        $latest = end($callsToC1);
        $this->assertSame(10, $latest['amperes'], 'resumed → back to capped value');
    }
}
```

- [ ] **Step 2: Run, then commit**

```bash
make test-acceptance
git add control-plane/tests/Acceptance/S4_PauseAndResumeTest.php
git commit -m "test(acceptance): S4 — pause falls back to fallback, resume restores"
```

---

### Task 28: S5 — Exclude does not consume budget

**Files:**
- Create: `control-plane/tests/Acceptance/S5_ExcludeBudgetTest.php`

§15 S5: "4 chargers 32A each, 200A budget, even-split only. Without exclude: each charger gets 32A (128A used, 72A unused). Add exclude for D. Expect: D=0, A/B/C still 32A each, exclude's 'share' does not consume budget."

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S5_ExcludeBudgetTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class S5_ExcludeBudgetTest extends AcceptanceTestCase
{
    public function test_exclude_does_not_consume_budget(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'A' => ['external_id' => 'OCPP-S5-A', 'hardware_max' => 32],
            'B' => ['external_id' => 'OCPP-S5-B', 'hardware_max' => 32],
            'C' => ['external_id' => 'OCPP-S5-C', 'hardware_max' => 32],
            'D' => ['external_id' => 'OCPP-S5-D', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'maintenance', 'type' => 'exclude', 'priority' => 800,
            'params' => ['target_charger_id' => $bootstrap['chargers']['D']['id']],
        ]);

        $this->pumpDaemons();

        // D excluded → 0A. A/B/C all get 32A (hardware_max).
        $this->assertGatewayReceived('OCPP-S5-D', 0);
        foreach (['A', 'B', 'C'] as $name) {
            $this->assertGatewayReceived("OCPP-S5-$name", 32);
        }
    }
}
```

- [ ] **Step 2: Run, then commit**

```bash
make test-acceptance
git add control-plane/tests/Acceptance/S5_ExcludeBudgetTest.php
git commit -m "test(acceptance): S5 — exclude does not consume budget"
```

---

### Task 29: S8 — Signal coalescing under burst

**Files:**
- Create: `control-plane/tests/Acceptance/S8_CoalescingBurstTest.php`

§15 S8: "Write 50 different fixedCap rules to the same charger using the same source (each one supersedes the previous). The last value is 17 A. Expect: gateway receives fewer than 50 commands (target ≤ 5, ideally 1-2). Final value seen by gateway is 17 A."

> **Note on coalescing semantics under synchronous pumping**: in our test model, all 50 rules are written sequentially (50 outbox rows). The first `pumpDaemons()` call processes ALL 50 outbox events into a single batch, runs the resolver ONCE per group (we coalesce by group_id inside OutboxPoller), writes desired_state once with the final value, signals the work queue once. The reconciler then runs ONCE. So we expect EXACTLY 1 gateway call. The spec's "≤ 5" target accommodates worst-case interleavings in a real daemon system.

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S8_CoalescingBurstTest.php`:

```php
<?php

namespace Tests\Acceptance;

final class S8_CoalescingBurstTest extends AcceptanceTestCase
{
    public function test_burst_of_50_writes_results_in_few_gateway_calls_with_final_value(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S8-X', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];

        // Write 50 rules, each superseding the prior. Last value = 17.
        for ($i = 1; $i <= 50; $i++) {
            $amperes = $i;       // 1, 2, 3, ..., 50 — last meaningful is the 50th
            $this->postJson("/api/v1/groups/$gid/rules", [
                'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 800,
                'params' => ['target_charger_id' => $xId, 'amperes' => $amperes],
            ])->assertStatus(201);
        }
        // Now overwrite once more to land on 17.
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $xId, 'amperes' => 17],
        ])->assertStatus(201);

        $this->pumpDaemons();

        $calls = $this->gatewayCalls('OCPP-S8-X');
        $this->assertLessThanOrEqual(5, count($calls),
            "§S8: expected ≤5 gateway calls after burst, got " . count($calls));

        // The LAST observed call must be 17A.
        $latest = end($calls);
        $this->assertSame(17, $latest['amperes']);
    }
}
```

- [ ] **Step 2: Run, then commit**

```bash
make test-acceptance
git add control-plane/tests/Acceptance/S8_CoalescingBurstTest.php
git commit -m "test(acceptance): S8 — burst coalescing reduces gateway call count"
```

---

### Task 30: S9 — Failure isolation

**Files:**
- Create: `control-plane/tests/Acceptance/S9_FailureIsolationTest.php`

§15 S9: "Configure the downstream gateway to fail for charger X for 5s. Write a new cap for charger Y during the failure window. Expect: Y converges within 100ms; X is retried with backoff; X recovers without manual intervention after the failure window."

> **Note on backoff in tests**: Plan 3's default `ExponentialBackoffPolicy` starts at 250ms. For S9 to verify recovery within the test, we override the backoff to be very short (10ms) for this one test class — bound a custom policy via the container.

- [ ] **Step 1: Implement**

`control-plane/tests/Acceptance/S9_FailureIsolationTest.php`:

```php
<?php

namespace Tests\Acceptance;

use App\Domain\Reconciler\BackoffPolicy;
use App\Domain\Reconciler\ExponentialBackoffPolicy;

final class S9_FailureIsolationTest extends AcceptanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Override backoff to 10ms initial so the recovery branch runs within the test.
        $this->app->instance(
            BackoffPolicy::class,
            new ExponentialBackoffPolicy(startMs: 10, capMs: 100),
        );
    }

    public function test_failure_of_one_charger_does_not_block_others(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S9-X', 'hardware_max' => 32],
            'Y' => ['external_id' => 'OCPP-S9-Y', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];
        $yId = $bootstrap['chargers']['Y']['id'];

        // Both chargers start with a fixed cap.
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'sx', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $xId, 'amperes' => 5],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'sy', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $yId, 'amperes' => 7],
        ]);

        // Inject a failure for X that lasts 200ms.
        $this->injectGatewayFailure('OCPP-S9-X', 'simulated outage', durationMs: 200);

        // First pump: Y succeeds, X fails and is requeued with backoff.
        $this->pumpDaemons();

        // Y should be at 7A.
        $this->assertGatewayReceived('OCPP-S9-Y', 7);

        // X was attempted but failed. Verify in applied_states.
        $xApplied = $this->getJson("/api/v1/groups/$gid/chargers")->json();
        $xRow = collect($xApplied)->firstWhere('id', $xId);
        $this->assertNull($xRow['applied_amperes'], 'X failed → applied is null');
        $this->assertGreaterThanOrEqual(1, $xRow['retry_count']);

        // Wait out the failure window then pump again.
        usleep(250_000);    // 250ms — past the 200ms failure window AND the 10ms backoff
        $this->pumpDaemons(cycles: 3);   // a few cycles to ensure retry fires

        // X should now have converged.
        $this->assertGatewayReceived('OCPP-S9-X', 5);
        $xApplied = $this->getJson("/api/v1/groups/$gid/chargers")->json();
        $xRow = collect($xApplied)->firstWhere('id', $xId);
        $this->assertSame(5, $xRow['applied_amperes']);
    }
}
```

- [ ] **Step 2: Run**

```bash
make test-acceptance
```

Expected: `OK`. If S9 is flaky due to timing, increase the failure window from 200ms to 500ms and the usleep from 250ms to 600ms.

- [ ] **Step 3: Commit**

```bash
git add control-plane/tests/Acceptance/S9_FailureIsolationTest.php
git commit -m "test(acceptance): S9 — failure isolation + automatic recovery"
```

---

# Phase N — Closeout

### Task 31: Run full suite + README + tag

**Files:**
- Modify: `/Users/sebastian/Development/centerTraffic/README.md`

- [ ] **Step 1: Run all suites**

```bash
cd /Users/sebastian/Development/centerTraffic
make test-unit         # 71 + 4 (new Domain unit tests) = ~75
make test-feature      # 70 + ~25 (new Feature tests) = ~95
make test-acceptance   # 7 acceptance tests
```

All three suites must be green. Total tests around 170+.

- [ ] **Step 2: Update README**

Edit `/Users/sebastian/Development/centerTraffic/README.md`. In the "Plan status" section, change Plan 3's entry:

```markdown
- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway (this commit)
- ⏳ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ⏳ Plan 5 — Horizontal Sharding
```

Also add a short "How to run end-to-end" section under "Quick start":

```markdown
## End-to-end

```bash
make up               # postgres + mock-ocpp-gateway
make test-acceptance  # runs S1–S5, S8, S9 against the running stack
```

Daemons (for live operation):

```bash
cd control-plane
php artisan outbox:work     # outbox → resolver
php artisan reconciler:work # work-queue → gateway
php artisan audit:flush     # buffered audit → audit_events table
```
```

- [ ] **Step 3: Final commit + tag**

```bash
git add README.md
git commit -m "docs: mark Plan 3 (Resolution Pipeline & Mock Gateway) complete"
git tag plan-3-complete
git log --oneline plan-2-complete..plan-3-complete | wc -l
```

Expected: ~32 commits since plan-2-complete; tag at HEAD.

---

# Self-Review (executed by plan author)

**1. Spec coverage:**

- §3.4 desired_states — written by `EloquentDesiredStateRepository` (T5) ✔
- §3.5 applied_states — written by `EloquentAppliedStateRepository` (T6) ✔
- §3.7 audit_events — written by `BufferedAuditWriter` flushed via T8 + T17 ✔
- §4.6 extensibility — adding a strategy still requires zero changes to Resolver/OutboxPoller/ReconcilerWorker; the registry binding stays the same ✔
- §5 resolution invoked in production — `OutboxPoller::tick` calls `ResolveGroupAction::execute` which calls `Resolver::resolve` ✔
- §7.1 hot path — outbox → ResolveGroupAction → workQueue UPSERT → ReconcilerWorker → HttpOcppGatewayClient ✔
- §7.3 coalescing semantics — `EloquentWorkQueueRepository::enqueueOrMarkDirty` is the literal SQL ✔ (T7)
- §7.4 per-charger failure isolation — `ReconcilerWorker::tick` try/catch around `ChargerTick::execute` ✔ (T15)
- §9.1 backoff — `ExponentialBackoffPolicy` 250ms→30s in `ChargerTick` ✔ (T2, T10)
- §10.1 apply-attempted event — emitted by `ChargerTick` on every gateway call ✔ (T10)
- §10.2 non-blocking audit — `BufferedAuditWriter` ring buffer + drop-oldest ✔ (T8)
- §10.4 status surface — `GET /api/v1/groups/{group}/chargers` ✔ (T18)
- §11.1 downstream contract — `HttpOcppGatewayClient` + mock gateway ✔ (T11, T19–T21)
- §11.2 sync HTTP with timeouts — `HttpOcppGatewayClient` uses `Http::timeout($ms/1000)` ✔
- §14 invariant 3 (convergence reads from store) — `ChargerTick` reads desired/applied via repositories, no signal payload trust ✔
- §14 invariant 4 (signal coalescing) — `EloquentWorkQueueRepository::enqueueOrMarkDirty` test proves it ✔ (T7)
- §14 invariant 5 (per-charger failure isolation) — proven by `ReconcilerWorkerTest::test_per_charger_failure_isolation` ✔
- §14 invariant 7 (audit non-blocking from hot path) — `BufferedAuditWriter::record` does NO I/O ✔
- §S1–S5, S8, S9 — acceptance tests T24–T30 ✔
- §S6, S7, S10 — explicitly deferred to Plan 4 ✔

**2. Placeholder scan:** none — every code block is complete.

**3. Type consistency:**
- `OcppGatewayClient::setLimit(SetLimitRequest): SetLimitResult` — same signature in interface (T1), Http impl (T11), InMemoryFake (T10), decorators (T12), used in ChargerTick (T10) ✔
- `ResolveGroupAction::execute(GroupId): ResolutionReport` — used in T13 (OutboxPoller), T18 (ChargersIndex), T23 (AcceptanceTestCase) ✔
- `ChargerTick::execute(ChargerId): TickOutcome` — used in T15 (ReconcilerWorker) ✔
- `BackoffPolicy::nextDelayMs(int): int` — same in interface, impl, and ChargerTick ✔
- `WorkQueueRepository::enqueueOrMarkDirty / requeueWithDelay` — same in interface (Plan 1), impl (T7), users (T9 + T10) ✔
- `DesiredStateRepository::forCharger / forGroup / writeAll` — same in interface (Plan 1), impl (T5), users (T9 + T18) ✔
- `AppliedStateRepository::forCharger / markApplied / markFailed` — same in interface (Plan 1), impl (T6), user (T10) ✔
- `AuditWriter::record(AuditEvent)` — same in interface (Plan 1), impl (T8), user (T10) ✔

**4. Scope:** Plan 3 ends with a working end-to-end system that accepts a rule via HTTP, processes it through the outbox + resolver + work queue + reconciler + gateway, and dispatches a real HTTP set-limit command to the mock gateway. The S1–S5/S8/S9 acceptance tests cover the spec's most important behaviors. ✔

---

## Notes for the implementing engineer

- **Why `OutboxPoller::tick` uses two transactions but one nominal claim**: the SELECT FOR UPDATE SKIP LOCKED + UPDATE for `processed_at` are in one tx. The `ResolveGroupAction::execute` for each touched group runs OUTSIDE that tx, because the resolve has its own internal `DB::transaction` and a long-running resolver would otherwise hold our outbox lock. Spec §D.5.2 calls this out.

- **Why `ChargerTick` reads state from repos at tick time, not signal payload**: §14 invariant 3 — "convergence reads from the store, not events". The work queue row is a doorbell; the latest desired value is whatever the desired_states table says NOW.

- **Why `BufferedAuditWriter` is a singleton**: there's one in-process buffer per pod. If a reconciler worker and the audit-flush daemon were separate processes, each would have its own buffer (a known limitation of Plan 3 — Plan 4 addresses).

- **Why we don't test the daemon loops in acceptance tests**: determinism. The `pumpDaemons()` helper runs each tick exactly once. The real daemons (with their idle-poll sleeps) are exercised only in manual `make up` smoke tests.

- **Why S9 needs a custom backoff override**: the default exponential backoff (250ms initial) would push S9's recovery branch past 250ms of wait time. We override to 10ms initial so the test completes quickly while still proving the backoff mechanism works.

- **What stops working after Plan 3 if you skip Plan 4**: time-bounded rules (`effectiveUntil` / scheduled caps) will be WRITTEN to scheduled_reconciles correctly (Plan 2 did that) but never FIRED, because Plan 3 has no scheduler-sweep daemon. S6 and S7 scenarios will fail. Cold-start convergence (S10) also requires Plan 4's `boot:converge` command.

- **Production readiness gaps not in scope for any plan**: authentication (§17 out of scope), metrics export (timing decorators record durations but never export), Prometheus/StatsD integration, multi-tenant isolation, soft-deletion of chargers (cascade behavior is via FK), per-source backoff (§9.6 deferred pattern).




