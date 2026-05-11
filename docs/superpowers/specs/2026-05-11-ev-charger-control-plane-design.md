# EV Charger Current-Limit Control Plane — Laravel Design

**Status:** approved 2026-05-11
**Spec source:** [`spec.md`](../../../spec.md)
**Scope:** full spec including §12 horizontal sharding.

This document is the implementation design for the business spec at the
repository root. It pins technology choices, decomposes the system into
layers, and shows where each spec section maps into code. Every choice
is traceable to a spec section; non-load-bearing details are called out
as such.

---

## 1. Tech baseline

| layer | choice | reason |
|---|---|---|
| Framework | **Laravel 12.x** | LTS, native PSR-4, mature container, queue + console primitives |
| Language | **PHP 8.3+** | readonly classes, backed enums, typed properties |
| Database | **PostgreSQL 16** | partial unique index (§6.1), `FOR UPDATE SKIP LOCKED` (§6.6), `jsonb` for rule params |
| Tests | **PHPUnit 11** | classic xUnit suites: Unit / Feature / Acceptance |
| HTTP client | **GuzzleHttp** | ships with Laravel |
| Time | **`Clock` interface** + `CarbonImmutable` | tests freeze time without monkey-patching |
| Process supervisor | **Supervisor** under docker-compose | keeps long-running artisan daemons alive |
| Change-event substrate | **Transactional outbox table** | spec-recommended, durable, simpler than LISTEN/NOTIFY in PHP |
| Work queue | **Custom Postgres-backed coalescing queue** | spec semantics (§7.3) don't map to default Laravel queues |
| Sharding | **Lease-based with TTL** | handles pod join/leave gracefully (§12.2) |

### 1.1 Repository layout

```
centerTraffic/
├── spec.md                                   business spec (canonical)
├── docs/superpowers/specs/                   this document
├── docker-compose.yml                        postgres + control-plane + mock-ocpp-gateway + supervisor
├── Makefile                                  ./make up | test | fresh
├── control-plane/                            main Laravel app
│   ├── app/
│   │   ├── Domain/                           pure PHP — no Eloquent
│   │   ├── Application/                      use-case orchestration (transactions, outbox emit)
│   │   ├── Infrastructure/                   Eloquent repos, HTTP gateway, daemons
│   │   ├── Http/                             thin controllers, requests, resources
│   │   └── Console/Commands/                 long-running daemons
│   ├── config/control_plane.php              SLA knobs, poll intervals, backoff
│   ├── database/migrations/
│   └── tests/{Unit,Feature,Acceptance}/
└── mock-ocpp-gateway/                        simulated downstream (separate Laravel app)
    ├── app/Http/Controllers/SetLimitController.php
    ├── routes/api.php                        POST /v1/set-limit, admin endpoints for tests
    └── config/mock_gateway.php               latency profile, failure injection
```

Two Laravel apps in one repo. They share `docker-compose.yml` and the
`Makefile` but no code. Talking over real HTTP is intentional — it
exercises the full dispatch path (§11.1) in acceptance tests.

---

## 2. Database schema

All UUIDs (`gen_random_uuid()`). One Postgres schema (`public`).

```sql
-- §3.1
groups (
  id              uuid PRIMARY KEY,
  name            text NOT NULL,
  max_amperes     integer NOT NULL CHECK (max_amperes > 0),
  created_at, updated_at
);

-- §3.2
chargers (
  id                    uuid PRIMARY KEY,
  group_id              uuid NOT NULL REFERENCES groups ON DELETE CASCADE,
  name                  text NOT NULL,
  external_id           text NOT NULL UNIQUE,            -- OCPP serial
  hardware_max_amperes  integer NOT NULL,
  confirmation_required boolean NOT NULL DEFAULT false,
  created_at, updated_at
);

-- §3.3 + §6.1 source-uniqueness invariant
rules (
  id              uuid PRIMARY KEY,
  group_id        uuid NOT NULL REFERENCES groups ON DELETE CASCADE,
  source          text NOT NULL,
  type            text NOT NULL,                          -- enum: fixed_cap | even_split | exclude | reserve | scheduled_cap
  priority        integer NOT NULL,
  status          text NOT NULL DEFAULT 'active',         -- enum: active | paused
  params          jsonb NOT NULL,
  effective_from  timestamptz NULL,
  effective_until timestamptz NULL,
  superseded_at   timestamptz NULL,
  paused_by       text NULL,
  pause_reason    text NULL,
  paused_until    timestamptz NULL,
  created_at      timestamptz NOT NULL DEFAULT now(),
  updated_at      timestamptz NOT NULL
);

-- THE invariant (§6.1) — store-level enforcement under concurrent writers:
CREATE UNIQUE INDEX rules_one_active_per_source
  ON rules (group_id, source)
  WHERE superseded_at IS NULL;

CREATE INDEX rules_active_by_group ON rules (group_id, priority DESC, created_at DESC)
  WHERE superseded_at IS NULL AND status = 'active';

-- §3.4
desired_states (
  charger_id      uuid PRIMARY KEY REFERENCES chargers ON DELETE CASCADE,
  amperes         integer NOT NULL,
  source_rule_id  uuid NULL REFERENCES rules,             -- attribution (§5.5)
  updated_at      timestamptz NOT NULL
);

-- §3.5
applied_states (
  charger_id      uuid PRIMARY KEY REFERENCES chargers ON DELETE CASCADE,
  amperes         integer NULL,
  applied_at      timestamptz NULL,
  retry_count     integer NOT NULL DEFAULT 0,
  last_error      text NULL,
  dirty           boolean NOT NULL DEFAULT false,
  next_attempt_at timestamptz NULL
);

-- §3.6
scheduled_reconciles (
  id              uuid PRIMARY KEY,
  group_id        uuid NOT NULL REFERENCES groups ON DELETE CASCADE,
  fire_at         timestamptz NOT NULL,
  reason          text NOT NULL,
  source_rule_id  uuid NULL REFERENCES rules ON DELETE CASCADE,
  claimed_at      timestamptz NULL,
  fired_at        timestamptz NULL
);
CREATE INDEX scheduled_reconciles_due ON scheduled_reconciles (fire_at)
  WHERE fired_at IS NULL;

-- §3.7 + §10.2 audit (append-only, best-effort)
audit_events (
  id           bigserial PRIMARY KEY,
  type         text NOT NULL,                              -- enum: apply_attempted | rule_changed | ...
  charger_id   uuid NULL,
  group_id     uuid NULL,
  rule_id      uuid NULL,
  payload      jsonb NOT NULL,
  occurred_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_charger_time ON audit_events (charger_id, occurred_at DESC);
CREATE INDEX audit_rule_time    ON audit_events (rule_id, occurred_at DESC);

-- §7.2 transactional change-event outbox
outbox_events (
  id           bigserial PRIMARY KEY,
  type         text NOT NULL,                              -- 'rule_changed' | 'desired_changed'
  group_id     uuid NOT NULL,
  payload      jsonb NOT NULL,
  created_at   timestamptz NOT NULL DEFAULT now(),
  claimed_at   timestamptz NULL,
  processed_at timestamptz NULL
);
CREATE INDEX outbox_unprocessed ON outbox_events (group_id, id) WHERE processed_at IS NULL;

-- §7.3 signal-coalesced work queue (one row per charger, max)
charger_work_queue (
  charger_id      uuid PRIMARY KEY REFERENCES chargers ON DELETE CASCADE,
  enqueued_at     timestamptz NOT NULL DEFAULT now(),
  claimed_at      timestamptz NULL,
  claimed_by      text NULL,
  dirty           boolean NOT NULL DEFAULT false,
  next_attempt_at timestamptz NULL                          -- per-charger backoff
);

-- §12.2 lease-based sharding
shard_leases (
  shard_id    integer PRIMARY KEY,
  owner_pod   text NULL,
  expires_at  timestamptz NULL,
  renewed_at  timestamptz NULL
);
```

**Key design notes:**

1. **The partial unique index on `rules`** (`rules_one_active_per_source`)
   is the *store-level* enforcement of §6.1. Application code attempts
   supersede-then-insert in a single transaction; on a `23505` unique
   violation it raises `ConcurrentRuleWriteException`, retried once.

2. **`charger_work_queue` is one PK-per-charger.** "Enqueue or mark dirty"
   is a single atomic UPSERT (see §4.2 below). This satisfies §7.3's "key
   in queue at most once" requirement without needing a custom locking
   protocol.

3. **`outbox_events.group_id`** lets the poller scope to *owned shards*.
   Each pod processes only events for groups whose shard it leases.

4. **Shard space is fixed** (default 256). Group → shard via
   `abs(hashtext(group_id::text)) % 256`. Pods own ranges of shard_ids.

5. **No separate `archived` status** (§14): `superseded_at` is the
   single "rule is gone" axis.

---

## 3. Domain layer (`app/Domain/`)

Pure PHP. No Eloquent, no facades, no `app()`. Unit-testable in
isolation.

### 3.1 Value objects, entities, Clock

```php
namespace App\Domain\Common;

final readonly class Amperes {
    public function __construct(public int $value) {
        if ($value < 0) throw new InvalidAmperesException("Negative amperes: $value");
    }
    public function min(Amperes $other): Amperes;
    public function isZero(): bool;
}

final readonly class GroupId   { public function __construct(public string $uuid) {} }
final readonly class ChargerId { public function __construct(public string $uuid) {} }
final readonly class RuleId    { public function __construct(public string $uuid) {} }

interface Clock { public function now(): \Carbon\CarbonImmutable; }
```

Entities (`Group`, `Charger`, `Rule`) are immutable readonly classes.
Behavior lives in domain services, not on entities.

### 3.2 RuleStrategy — Strategy pattern (§4)

```php
namespace App\Domain\Rule;

interface RuleStrategy {
    public function type(): RuleType;
    public function validateParams(array $params): array;                // throws InvalidRuleParamsException
    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void;
    /** @return iterable<CarbonImmutable> time boundaries needing scheduled wake-ups */
    public function timeBoundaries(Rule $rule): iterable;
}
```

Five implementations under `Strategies/`:

| class | §ref | claims budget? |
|---|---|---|
| `FixedCapStrategy`     | §4.1 | yes |
| `EvenSplitStrategy`    | §4.2 | yes (remaining, single redistribution pass) |
| `ExcludeStrategy`      | §4.3 | **no** (target → 0, budget unchanged) |
| `ReserveStrategy`      | §4.4 | yes (semantically distinct from FixedCap for audit) |
| `ScheduledCapStrategy` | §4.5 | yes when within active period; otherwise no-op |

**`RuleStrategyRegistry`** (Factory + Strategy lookup) maps `RuleType` →
strategy. Adding a new type (§4.6) = new class + one `register()` call
in `DomainServiceProvider`. The Resolver references the registry only.

### 3.3 EligibilityFilter — Specification pattern (§5.2)

```php
interface RuleSpecification { public function isSatisfiedBy(Rule $rule, Clock $clock): bool; }

final class NotPaused             implements RuleSpecification { ... }
final class NotSuperseded         implements RuleSpecification { ... }
final class WithinEffectiveWindow implements RuleSpecification { ... }

final class EligibilityFilter {
    public function __construct(private array $specs) {}
    public function filter(iterable $rules, Clock $clock): array { ... }
}
```

Scheduled-cap active-period check stays inside the strategy
(§4.5) — it's an evaluation-time check, not an eligibility predicate.

### 3.4 ResolutionContext — Chain-of-Responsibility state

Holds the per-resolve mutable state: `remainingBudget`, `claimed[]`,
`allocations[chargerId] = [amperes, sourceRuleId]`. Each strategy
receives the same context and may `claim()` chargers (consuming budget
or not) and read `unclaimedChargers()`.

Initialized per §5.3 step 1: every charger defaults to its hardware
max with no attribution.

### 3.5 Resolver — Chain of Responsibility driver

```php
final class Resolver {
    public function resolve(GroupId $g): DesiredStateMap {
        $group    = $this->groups->get($g);
        $chargers = $this->chargers->forGroup($g);
        $rules    = $this->rules->activeForGroup($g);          // ordered DESC priority, DESC created_at
        $eligible = $this->filter->filter($rules, $this->clock);

        $ctx = new ResolutionContext($group, $chargers);
        foreach ($eligible as $rule) {
            $this->strategies->for($rule->type)->evaluate($rule, $ctx, $this->clock);
        }
        return $ctx->result();
    }
}
```

Under ~30 lines. All work is in the strategies + context. The §5.4
Worked Example drops out as a unit test.

### 3.6 Repository interfaces (Dependency Inversion)

All persistence boundaries are interfaces in `Domain/`:

`RuleRepository`, `GroupRepository`, `ChargerRepository`,
`DesiredStateRepository`, `AppliedStateRepository`, `OutboxRepository`,
`ScheduledReconcileRepository`, `WorkQueueRepository`, `AuditWriter`.

Domain code depends only on these + `Clock`. Eloquent implementations
live in `Infrastructure/`. Shard-lease access is *not* a domain repository
— it is an internal detail of `LeaseBasedShardOwnership` (§5.5), which
itself implements the `ShardOwnership` domain interface.

All `activeForGroup`-style query methods on the repository interfaces
specify their ordering as part of the contract (e.g. `RuleRepository::activeForGroup`
must return rules ordered DESC by priority then DESC by created_at, per
§5.3 step 2).

### 3.7 Domain events

```php
final readonly class RuleChanged           { public function __construct(public GroupId $g, public RuleId $r) {} }
final readonly class DesiredStateChanged   { public function __construct(public ChargerId $c, public Amperes $newValue) {} }
final readonly class ApplyAttempted        { /* charger, ok, durationMs, error, ... */ }
```

Domain code emits to a collector; Application decides whether each goes
to the transactional outbox (`RuleChanged`, `DesiredStateChanged`) or to
the non-blocking audit buffer (`ApplyAttempted`).

### 3.8 Domain pattern recap

| pattern | usage |
|---|---|
| Strategy | `RuleStrategy` + 5 implementations |
| Factory | `RuleStrategyRegistry` |
| Chain of Responsibility | `Resolver` over `ResolutionContext` |
| Specification | `EligibilityFilter` composing `RuleSpecification`s |
| Repository | All `*Repository` interfaces |
| Value Object | `Amperes`, `GroupId`, `ChargerId`, `RuleId` |
| Dependency Inversion | Domain depends only on its own interfaces + `Clock` |

---

## 4. Application layer (`app/Application/`)

Orchestrates the domain: opens transactions, emits outbox events,
schedules wake-ups.

### 4.1 Actions — Command pattern (rule lifecycle)

One class per use case. `CreateRuleAction` is the prototype:

```php
final readonly class CreateRuleAction {
    public function execute(CreateRuleInput $in): Rule {
        $params = $this->strategies->for($in->type)->validateParams($in->params);
        $rule   = Rule::new($in->groupId, $in->source, $in->type, $in->priority, $params, ...);

        return $this->db->transaction(function () use ($rule) {
            $this->rules->supersedeAndInsert($rule);                                  // §6.2
            $this->outbox->publish(new RuleChanged($rule->groupId, $rule->id));       // §7.2 — same tx
            foreach ($this->strategies->for($rule->type)->timeBoundaries($rule) as $t) {
                $this->scheduler->schedule($rule->groupId, $t, "rule:{$rule->id->uuid}", $rule->id);
            }
            if ($rule->effectiveUntil) {
                $this->scheduler->schedule($rule->groupId, $rule->effectiveUntil, "rule_expiry:{$rule->id->uuid}", $rule->id);
            }
            return $rule;
        });
    }
}
```

Sibling actions: `UpdateRuleAction`, `PauseRuleAction`,
`ResumeRuleAction`, `SoftDeleteRuleAction`, `CreateGroupAction`,
`CreateChargerAction`. Same shape.

Concurrent-writer races (§S3): `EloquentRuleRepository::supersedeAndInsert`
catches Postgres error code `23505` from the partial unique index,
raises `ConcurrentRuleWriteException`. The action retries once after a
re-read; further failures bubble to the controller as **409 Conflict**.

### 4.2 ResolveGroupAction

Wraps `Resolver::resolve()` to write `desired_states` and signal the
work queue with diff-based coalescing:

```php
final readonly class ResolveGroupAction {
    public function execute(GroupId $g): ResolutionReport {
        return $this->db->transaction(function () use ($g) {
            $newDesired = $this->resolver->resolve($g);
            $oldDesired = $this->desiredStates->forGroup($g);
            $diff       = DesiredStateDiff::between($oldDesired, $newDesired);

            $this->desiredStates->writeAll($newDesired);
            foreach ($diff->changedChargers() as $chargerId) {
                $this->workQueue->enqueueOrMarkDirty($chargerId);                    // §7.3
            }
            return new ResolutionReport($g, $diff);
        });
    }
}
```

`enqueueOrMarkDirty` is one SQL statement (§7.3 contract):

```sql
INSERT INTO charger_work_queue (charger_id, enqueued_at)
VALUES (:id, now())
ON CONFLICT (charger_id) DO UPDATE
  SET dirty = (charger_work_queue.claimed_at IS NOT NULL),
      enqueued_at = LEAST(charger_work_queue.enqueued_at, EXCLUDED.enqueued_at);
```

- absent → insert (queued once)
- present, unclaimed → no-op (already queued, value will be re-read at tick time)
- present, claimed → set `dirty=true` (worker re-enqueues on completion)

### 4.3 ChargerTick — the reconciler's per-charger unit of work

```php
final readonly class ChargerTick {
    public function execute(ChargerId $id): TickOutcome {
        $charger = $this->chargers->byId($id);
        $desired = $this->desired->forCharger($id);
        $applied = $this->applied->forCharger($id);
        if ($applied->matches($desired)) return TickOutcome::NoOp;

        $started = $this->clock->now();
        try {
            $result = $this->gateway->setLimit(new SetLimitRequest(
                chargerExternalId: $charger->externalId,
                amperes: $desired->amperes,
                awaitAck: $charger->confirmationRequired,                            // §3.2
            ));
            $value = $charger->confirmationRequired
                ? $result->confirmedAmperes                                          // §11.1: trust gateway echo
                : $desired->amperes;                                                 // optimistic
            $this->applied->markApplied($id, $value, $this->clock->now());
            $this->audit->record(ApplyAttempted::success(...));                      // §10.2 non-blocking
            return TickOutcome::Applied;
        } catch (GatewayException $e) {                                              // §9.1
            $this->applied->markFailed($id, $e->getMessage(), $this->clock->now());
            $nextDelay = $this->backoff->nextDelay($applied->retryCount + 1);
            $this->workQueue->requeueWithDelay($id, $nextDelay);
            $this->audit->record(ApplyAttempted::failure(...));
            return TickOutcome::Failed;
        }
    }
}
```

Crucially:
- Reads desired from the store at tick time, not from a signal payload (§7.3, §14).
- Audit record is non-blocking — `AuditWriter::record` enqueues to a bounded in-process buffer (§10.2).
- One tick = one attempt. Backoff lives in the queue row (`next_attempt_at`); workers honor it via the claim SQL.
- `BackoffPolicy` is itself a strategy (`ExponentialBackoffPolicy`: 250ms → 30s, doubling) — the per-source variant from §9.6 slots in here later.

### 4.4 OcppGatewayClient — Adapter boundary

```php
namespace App\Domain\Ocpp;

interface OcppGatewayClient {
    public function setLimit(SetLimitRequest $req): SetLimitResult;       // throws GatewayException
}

final readonly class SetLimitRequest { /* chargerExternalId, amperes, awaitAck */ }
final readonly class SetLimitResult  { /* confirmedAmperes, durationMs */ }
```

Implementations: `HttpOcppGatewayClient` (production, Guzzle),
`InMemoryFakeOcppGatewayClient` (unit-test-only).

Decorators stack via container `extend()`:
`TimingGatewayDecorator` (metric), `LoggingGatewayDecorator` (struct logs).

### 4.5 Application pattern recap

| pattern | usage |
|---|---|
| Command (use-case) | `Actions/*Action` |
| Adapter | `OcppGatewayClient` interface + HTTP impl |
| Decorator | `Timing/LoggingGatewayDecorator` |
| Strategy | `BackoffPolicy` |
| Producer-Consumer + Bounded Buffer | `AuditWriter` + batch flusher |

---

## 5. Infrastructure layer (`app/Infrastructure/`)

Laravel-specific. Domain stays clean; this layer translates.

### 5.1 Eloquent mapper-repositories

Each domain repository interface has exactly one Eloquent implementation
under `Infrastructure/Persistence/Eloquent/`. Eloquent models are
private to this layer — referenced from `app/Domain/` is a code-review
red flag.

```php
final class EloquentRuleRepository implements RuleRepository {
    public function activeForGroup(GroupId $g): array {
        return RuleModel::query()
            ->where('group_id', $g->uuid)
            ->whereNull('superseded_at')
            ->where('status', 'active')
            ->orderByDesc('priority')->orderByDesc('created_at')
            ->get()->map(fn($r) => $this->toDomain($r))->all();
    }
    public function supersedeAndInsert(Rule $new): SupersedeResult {
        try {
            return $this->db->transaction(function () use ($new) {
                $superseded = RuleModel::query()
                    ->where('group_id', $new->groupId->uuid)
                    ->where('source', $new->source)
                    ->whereNull('superseded_at')
                    ->lockForUpdate()
                    ->update(['superseded_at' => now()]);
                RuleModel::query()->insert($this->toRow($new));
                return new SupersedeResult(supersededCount: $superseded);
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23505')
                throw new ConcurrentRuleWriteException($new->source, $new->groupId, previous: $e);
            throw $e;
        }
    }
    private function toDomain(RuleModel $r): Rule { /* hydrate VOs, enums */ }
    private function toRow(Rule $r): array        { /* dehydrate */ }
}
```

`toDomain` / `toRow` are the only points where Eloquent shape meets
domain shape.

### 5.2 Outbox poller (`outbox:work` daemon)

Idle poll: 50 ms. Spec §8 SLA is 100 ms p99 from rule write to
dispatch; the poll latency contributes most of this on a quiet system.
Under load the loop never sleeps.

```php
public function tick(): int {
    $owned = $this->shards->ownedGroupIds();
    if (empty($owned)) return 0;

    $rows = $this->db->transaction(function () use ($owned) {
        $rows = $this->db->select(<<<SQL
            SELECT id, group_id FROM outbox_events
            WHERE processed_at IS NULL AND group_id = ANY(?)
            ORDER BY id FOR UPDATE SKIP LOCKED LIMIT 100
        SQL, [$owned]);
        foreach ($rows as $r) {
            $this->db->statement('UPDATE outbox_events SET processed_at = now() WHERE id = ?', [$r->id]);
        }
        return $rows;
    });
    $touched = array_unique(array_column($rows, 'group_id'));
    foreach ($touched as $gid) {
        $this->resolve->execute(new GroupId($gid));   // OUTSIDE the outbox tx — slow resolves don't hold locks
    }
    return count($rows);
}
```

If the pod dies between `processed_at` mark and resolve, §9.4 cold-start
re-resolution covers it.

### 5.3 Scheduler sweeper (`scheduler:sweep` daemon)

1 Hz poll (dominates §8 time-boundary precision target of 2 s p99).

```php
public function tick(): int {
    $rows = $this->db->select(<<<SQL
        SELECT id, group_id FROM scheduled_reconciles
        WHERE fired_at IS NULL AND fire_at <= now() AND group_id = ANY(?)
        ORDER BY fire_at FOR UPDATE SKIP LOCKED LIMIT 100
    SQL, [$this->shards->ownedGroupIds()]);
    foreach ($rows as $r) {
        $this->db->statement('UPDATE scheduled_reconciles SET fired_at = now() WHERE id = ?', [$r->id]);
        $this->resolve->execute(new GroupId($r->group_id));
    }
    return count($rows);
}
```

### 5.4 Reconciler worker (`reconciler:work` daemon)

Claim with SKIP LOCKED + `next_attempt_at <= now()`. Concurrency
configurable (default 50 per pod; §12.3 allows 100–200).

```php
public function tick(): int {
    $claims = $this->db->select(<<<SQL
        UPDATE charger_work_queue
        SET claimed_at = now(), claimed_by = ?
        WHERE charger_id IN (
            SELECT charger_id FROM charger_work_queue
            WHERE claimed_at IS NULL
              AND (next_attempt_at IS NULL OR next_attempt_at <= now())
              AND charger_id = ANY(?)
            ORDER BY enqueued_at FOR UPDATE SKIP LOCKED LIMIT ?
        )
        RETURNING charger_id, dirty
    SQL, [$this->workerId, $this->shards->ownedChargerIds(), $this->concurrency]);

    foreach ($claims as $c) {
        try {
            $this->tick->execute(new ChargerId($c->charger_id));
        } catch (\Throwable $e) {
            $this->log->error('charger_tick_crashed', ['charger_id' => $c->charger_id, 'e' => $e]);
        } finally {
            $this->finalize($c->charger_id);
        }
    }
    return count($claims);
}

private function finalize(string $chargerId): void {
    $this->db->statement(<<<SQL
        DELETE FROM charger_work_queue
        WHERE charger_id = ? AND dirty = false AND claimed_by = ?
    SQL, [$chargerId, $this->workerId]);
    $this->db->statement(<<<SQL
        UPDATE charger_work_queue
        SET claimed_at = NULL, claimed_by = NULL, dirty = false, enqueued_at = now()
        WHERE charger_id = ? AND dirty = true
    SQL, [$chargerId]);
}
```

Per-charger failure isolation (§7.4): `try/catch` at the claim level.
One bad charger cannot affect siblings.

### 5.5 Shard-lease daemon (`shard:claim`) + ShardOwnership

```php
interface ShardOwnership {
    public function ownedGroupIds(): array;     // group UUIDs
    public function ownedChargerIds(): array;   // charger UUIDs in owned groups
    public function ownedShardIds(): array;     // raw shard ids for diagnostics
}

final class LeaseBasedShardOwnership implements ShardOwnership {
    // SHARD_COUNT = 256, LEASE_TTL = 30s, RENEW_INTERVAL = 10s
    // ownedGroupIds = SELECT group_id WHERE hash(group_id) % 256 IN (my_shard_ids)
    // cached for ~1s in-process
}
final class AllShardsOwnership implements ShardOwnership { /* tests + single-pod */ }
```

`ShardClaimer::tick()` renews owned leases, then attempts to claim free
or expired shards up to a fair share (`ceil(SHARD_COUNT / active_pods)`).

**Cold-start convergence (§S10, spec §12.4):** `boot:converge` artisan
command runs once at pod start — enumerates chargers in owned groups
and calls `workQueue->enqueueOrMarkDirty()` for each. ~50k inserts is
well under 1 s.

### 5.6 BufferedAuditWriter (non-blocking)

```php
final class BufferedAuditWriter implements AuditWriter {
    private array $buffer = [];
    public function record(AuditEvent $e): void {                      // hot path
        if (count($this->buffer) >= $this->maxBuffer) {
            array_shift($this->buffer);                                 // drop oldest (§10.2)
            $this->metrics->increment('audit.dropped');
        }
        $this->buffer[] = $e;
    }
    public function flush(): int {                                      // audit:flush daemon, 500 ms
        $batch = array_splice($this->buffer, 0, 1000);
        if ($batch) AuditEventModel::insert(array_map($this->toRow(...), $batch));
        return count($batch);
    }
}
```

Process-singleton via container; reconciler holds a process-local
buffer; `audit:flush` daemon drains.

### 5.7 Service-provider wiring

`App\Providers\DomainServiceProvider` — single grep-able file:

```php
public function register(): void {
    $this->app->singleton(Clock::class, SystemClock::class);

    $this->app->bind(RuleRepository::class,      EloquentRuleRepository::class);
    $this->app->bind(ChargerRepository::class,   EloquentChargerRepository::class);
    /* ...all other repos... */

    $this->app->bind(OcppGatewayClient::class, HttpOcppGatewayClient::class);
    $this->app->extend(OcppGatewayClient::class, fn($c, $a) => new TimingGatewayDecorator($c, $a[Metrics::class]));
    $this->app->extend(OcppGatewayClient::class, fn($c, $a) => new LoggingGatewayDecorator($c, $a['log']));

    $this->app->bind(ShardOwnership::class, fn($a) => $a['config']['control_plane.single_pod']
        ? new AllShardsOwnership()
        : new LeaseBasedShardOwnership($a[ConnectionInterface::class], $a['config']['control_plane.pod_id']));

    $this->app->singleton(RuleStrategyRegistry::class, fn() => new RuleStrategyRegistry([
        new FixedCapStrategy(), new EvenSplitStrategy(), new ExcludeStrategy(),
        new ReserveStrategy(),  new ScheduledCapStrategy(),
    ]));

    $this->app->singleton(EligibilityFilter::class, fn() => new EligibilityFilter([
        new NotPaused(), new NotSuperseded(), new WithinEffectiveWindow(),
    ]));

    $this->app->singleton(BackoffPolicy::class, fn() => new ExponentialBackoffPolicy(start: 250, cap: 30_000));
}
```

### 5.8 Daemon process model (supervisor)

| process | command | idle poll |
|---|---|---|
| Outbox poller        | `php artisan outbox:work`            | 50 ms |
| Scheduler sweeper    | `php artisan scheduler:sweep`        | 1 s |
| Reconciler workers (N=2) | `php artisan reconciler:work --worker-id=A` (and `B`) | 20 ms |
| Shard claimer        | `php artisan shard:claim`            | 10 s |
| Audit flusher        | `php artisan audit:flush`            | 500 ms |

All commands handle SIGTERM gracefully: finish in-flight claims, release
leases by setting `expires_at = now()`. The first daemon to start runs
`boot:converge` once.

### 5.9 Infrastructure pattern recap

| pattern | usage |
|---|---|
| Repository (impl) | `Eloquent*Repository` mappers |
| Adapter | `HttpOcppGatewayClient` |
| Decorator | `Timing/LoggingGatewayDecorator` via `extend()` |
| Strategy (infra) | `ShardOwnership` (`LeaseBased`/`AllShards`) |
| Producer-Consumer | All four daemons over their respective tables |
| Bounded Buffer | `BufferedAuditWriter` (drop-oldest) |
| Template Method | Daemon `tick()` shape shared across daemons |

---

## 6. HTTP API surface (§13)

All endpoints under `/api/v1/`. Controllers are thin (~15 lines); they
call actions and serialize via `Resource` classes.

| Method | Path | Action |
|---|---|---|
| POST   | `/api/v1/groups`                          | `CreateGroupAction` |
| GET    | `/api/v1/groups/{group}`                  | Read |
| DELETE | `/api/v1/groups/{group}`                  | Cascade-delete (§3.1) |
| POST   | `/api/v1/groups/{group}/chargers`         | `CreateChargerAction` |
| GET    | `/api/v1/groups/{group}/chargers`         | List with desired/applied/drift/source-rule (§10.4) |
| POST   | `/api/v1/groups/{group}/rules`            | `CreateRuleAction` |
| PATCH  | `/api/v1/rules/{rule}`                    | `UpdateRuleAction` |
| POST   | `/api/v1/rules/{rule}/pause`              | `PauseRuleAction` (idempotent) |
| POST   | `/api/v1/rules/{rule}/resume`             | `ResumeRuleAction` (idempotent) |
| DELETE | `/api/v1/rules/{rule}`                    | `SoftDeleteRuleAction` |
| GET    | `/api/v1/rules`                           | Filter by group/source/type/status; superseded visibly distinct |
| GET    | `/api/v1/rules/{rule}`                    | Single rule + supersession chain (§10.4) |
| GET    | `/api/v1/rules/{rule}/audit`              | Apply attempts attributed to this rule |
| GET    | `/api/v1/chargers/{charger}/audit`        | Apply attempts for this charger |

**Validation**: `Http/Requests/*FormRequest` validates shape;
rule-type-specific params validation is delegated to
`RuleStrategyRegistry::for($type)->validateParams($params)` (SRP — the
strategy owns its params schema).

**Resources** in `Http/Resources/` shape JSON output: `RuleResource`,
`ChargerStatusResource`, `AuditEventResource`. Eloquent attributes are
never serialized directly.

**Error mapping**:
- `InvalidRuleParamsException` → 422 with field-level details
- `ConcurrentRuleWriteException` → 409 Conflict
- `RuleNotFoundException` → 404
- Unhandled domain exceptions → 500 (logged)

**Authentication**: out of scope per §17; routes are open. Production
deployment is assumed behind an authenticating proxy.

---

## 7. Mock OCPP gateway (`mock-ocpp-gateway/`)

Separate Laravel app. Simulates the §11.1 contract realistically enough
that the control-plane's `HttpOcppGatewayClient` is exercised over real
HTTP in acceptance tests.

**Endpoint**: `POST /v1/set-limit` — body `{ chargerExternalId, amperes, awaitAck }`

Behavior (configurable via `config/mock_gateway.php`):
- `latency.fire_and_forget_ms`: returns immediately (0–30 ms simulated work).
- `latency.await_ack_ms`: when `awaitAck=true`, sleeps 30–250 ms (matches §16) then returns `{ confirmedAmperes: <amperes> }`.
- `failure_injection`: in-memory store `failures[externalId] = { until, status }`. While in the failure window, returns 500. Tests POST to `/test/inject-failure` (only registered when `APP_ENV=testing`) to set up.
- `request_log`: in-memory list, exposed via `GET /test/calls` for test assertions.

The two apps share `docker-compose.yml` only.

---

## 8. Testing strategy

Three suites, distinct contracts.

### 8.1 `tests/Unit` — pure-PHP, no DB, no HTTP

In-memory fakes of every repository interface. Whole suite < 1 s.

- **`ResolverTest`** — reproduces §5.4 Worked Example exactly. Edge cases: empty group, even-split-only, tied priorities (newest wins), all chargers excluded.
- **`<EachStrategy>Test`** — per-strategy:
  - `ExcludeStrategyTest` asserts §4.3 "does not consume budget" (§S5).
  - `EvenSplitStrategyTest` asserts §5.3 single-redistribution-pass with clamped chargers.
  - `ScheduledCapStrategyTest` walks active/inactive periods via a `FakeClock`.
- **`EligibilityFilterTest`** — paused/superseded/out-of-window all invisible.
- **`AmperesTest`**, **`ResolutionContextTest`** — value-object correctness.
- **`ChargerTickTest`** — fake gateway/repos/audit; tests noop-when-matched, sync vs fire-and-forget pathing, failure path requeues with backoff.

These are the bedrock — if they pass, the resolution algorithm is correct.

### 8.2 `tests/Feature` — DB + HTTP, single process

`RefreshDatabase` against a dedicated Postgres test database.

- **`CreateRuleActionTest`** — supersede-then-insert is atomic; outbox row exists post-commit; `scheduled_reconciles` populated for time boundaries.
- **`ConcurrencyTest`** — two parallel processes (`pcntl_fork` or two transactions) race the same `(group, source)`. Assert exactly one wins, the other raises `ConcurrentRuleWriteException`. With retry-once policy: both eventually succeed.
- **`OutboxPollerTest`** — write a rule, run one `OutboxPoller::tick()`, assert `ResolveGroupAction` ran and `desired_states` updated.
- **`WorkQueueCoalescingTest`** — `enqueueOrMarkDirty` semantics in all three states. Critical for §S8.
- **HTTP API tests** — every endpoint, happy + sad paths.

### 8.3 `tests/Acceptance` — black-box S1–S10

Bring up control-plane + postgres + mock-ocpp-gateway via
docker-compose. Hit the REST API; observe mock-gateway call log; assert.

Tiny helper:

```php
abstract class AcceptanceTestCase extends TestCase {
    protected function withRunningStack(callable $fn): void;
    protected function mockGatewayCalls(?string $chargerId = null): array;     // GET /test/calls
    protected function injectGatewayFailure(string $chargerId, int $durationMs): void;
    protected function assertGatewayReceived(string $chargerId, int $amperes, int $withinMs): void;
}
```

| Scenario | Test class | Asserts |
|---|---|---|
| **S1** | `S1_SingleFixedCapTest` | gateway receives 10A within 100 ms; others at hardware max via even-split |
| **S2** | `S2_PriorityRegardlessOfOrderTest` | final A=5A; lower-priority rules remain but inactive |
| **S3** | `S3_SupersedeOnCreateTest` | new wins within 100 ms; old has `superseded_at`; partial unique prevents two active |
| **S4** | `S4_PauseAndResumeTest` | falls back to even-split on pause; restores on resume |
| **S5** | `S5_ExcludeBudgetTest` | excluded charger=0A; others at hardware max |
| **S6** | `S6_ScheduledCapWindowTest` | 5A during window, default outside; transitions within 2 s, no manual signal |
| **S7** | `S7_RuleExpiryTest` | 12A → default within 2 s of `effectiveUntil`; durable wake-up did it |
| **S8** | `S8_CoalescingBurstTest` | 50 rapid writes → ≤5 gateway calls; final value is last one |
| **S9** | `S9_FailureIsolationTest` | charger Y converges <100 ms while X is failing; X recovers post-window |
| **S10** | `S10_ColdStartTest` | corrupt `applied_state`, restart, drift corrected within 10 s, exactly one gateway call |

§16 reference-timing measurements come for free — same harness logs
dispatch latencies.

### 8.4 What the tests prove

- **Unit suite** → algorithm correctness.
- **Feature suite** → Laravel/Postgres wiring correctness, source-uniqueness under concurrency.
- **Acceptance suite** → §14 hard invariants under realistic conditions.

All three suites passing = the build is correct against the spec.

---

## 9. Spec ↔ implementation mapping

| Spec section | Implementation |
|---|---|
| §3 Domain | `app/Domain/{Group,Charger,Rule,State,Sharding}` + DB tables in §2 |
| §4 Rule types | `app/Domain/Rule/Strategies/*` (5 strategies) |
| §4.6 Extensibility | New strategy class + register in `DomainServiceProvider` |
| §5 Resolution | `app/Domain/Resolver/Resolver.php` walking `ResolutionContext` |
| §5.2 Eligibility | `EligibilityFilter` + `RuleSpecification`s |
| §6.1 Source uniqueness | Partial unique index + `EloquentRuleRepository::supersedeAndInsert` |
| §6.2 Creation atomicity | Single `DB::transaction` in `CreateRuleAction` |
| §6.6 Durable wake-ups | `scheduled_reconciles` + `SchedulerSweeper` (1 Hz, SKIP LOCKED) |
| §7.1 Hot path | Outbox (50 ms) → resolve → workQueue UPSERT → reconciler → HTTP gateway |
| §7.2 Transactional events | Outbox row in same tx as rule write |
| §7.3 Coalescing | `charger_work_queue.dirty` + `enqueueOrMarkDirty` UPSERT |
| §7.4 Failure isolation | try/catch at `ReconcilerWorker::tick`; per-row backoff |
| §8 SLAs | Tuned poll intervals; Postgres on loopback in tests |
| §9.1 Backoff | `ExponentialBackoffPolicy` 250 ms → 30 s |
| §9.3 Convergent | `ChargerTick` reads desired from store |
| §9.4 Restart | `boot:converge` re-enqueues every owned charger; wake-ups persist |
| §10.1–10.3 Audit | `BufferedAuditWriter` + `audit:flush` daemon + metrics |
| §10.4 Status surfaces | `GET /api/v1/groups/{id}/chargers`, `GET /api/v1/rules/{id}` |
| §11 Downstream | `HttpOcppGatewayClient` → `mock-ocpp-gateway` |
| §12 Sharding | `shard_leases` + `LeaseBasedShardOwnership` + `shard:claim` |
| §13 API | Routes in §6 |
| §14 Invariants | Each has ≥ 1 acceptance test |
| §14 Don'ts | Architecturally prevented (see §10 below) |
| §15 Acceptance | `tests/Acceptance/S1_…S10_*Test.php` |

---

## 10. How the design honors §14 "Don'ts"

| Don't | Prevented by |
|---|---|
| In-process timers for rule expiry / scheduled caps | `scheduled_reconciles` table + `scheduler:sweep` daemon — no `setTimeout`-equivalent anywhere |
| Embed new desired value in change event | Outbox payload carries `(group_id, rule_id)` only; `ChargerTick` reads desired from `desired_states` |
| Retry at HTTP layer of downstream client | `HttpOcppGatewayClient` has no retry logic; retries live in reconciler tick + queue row |
| Separate `archived` status alongside `superseded_at` | Only `superseded_at` exists; no schema column for archived |
| Pre-spawn worker per charger | Reconciler is a fixed pool reading from `charger_work_queue` |
| Assume rule deletion needs a separate event | Soft-delete is a rule write; same outbox path |

---

## 11. Deferred (per spec §9.6) — architecturally enabled

These are not in scope for the initial build but the architecture leaves
clean seams:

- **Per-source retry policy.** `BackoffPolicy` is already a strategy; bind per-source via a `BackoffPolicyResolver`.
- **Circuit-breaker-as-a-rule.** New `CircuitBreakerStrategy` inserted by the reconciler after N failures; purely additive.
- **Async ack with command-id correlation.** New `pending_commands` table + timeout sweeper between `ChargerTick` and the gateway.
- **Combined applied + audit log.** Replace `applied_states` + `audit_events` with one append-only table; refactor only.

Explicitly out of scope per §17: authn/authz, billing, OCPP gateway
internals, operator UI, multi-region. None are blocked by this design.

---

## 12. Summary

The system is built in four layers under one Laravel app
(`control-plane/`), with a separate Laravel app for the mock downstream
(`mock-ocpp-gateway/`):

1. **Pure-PHP Domain** — Strategy (rule types), Chain of Responsibility (resolver), Specification (eligibility), Repository interfaces, value objects. Unit-testable without Laravel.
2. **Application** — Command-style actions opening transactions, emitting outbox events, scheduling wake-ups, running the resolver, signaling the work queue.
3. **Infrastructure** — Eloquent mapper-repos, HTTP gateway client + decorators, four/five long-running artisan daemons under Supervisor, lease-based shard ownership.
4. **HTTP** — Thin REST controllers wrapping actions.

Postgres provides the only persistence and the only coordination
substrate (outbox, scheduled_reconciles, charger_work_queue,
shard_leases) — all swept with `FOR UPDATE SKIP LOCKED`. Partial unique
indexes enforce hard invariants at the store level. Three test suites
prove algorithm correctness, wiring correctness, and end-to-end
acceptance.
