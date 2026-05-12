# Plan 5 — Horizontal Sharding Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add lease-based shard ownership so multiple control-plane pods can divide the fleet by group, with graceful pod join/leave and no double-acting on the same charger. Every existing daemon (outbox/scheduler/reconciler) and the `boot:converge` command becomes shard-aware. Single-pod deployments keep working unchanged via an `AllShardsOwnership` default.

**Architecture:** Three layers. (a) Domain interface `ShardOwnership` with two implementations: `AllShardsOwnership` (returns "all of it" — default for single-pod) and `LeaseBasedShardOwnership` (joins `shard_leases` to determine owned shard IDs, then maps to group/charger UUIDs via `abs(hashtextextended(group_id::text, 0)) % shard_count`). (b) `ShardClaimer` daemon renews owned leases periodically and claims free or expired shards up to fair share. (c) Each daemon (`OutboxPoller`, `SchedulerSweeper`, `ReconcilerWorker`) and `BootConverge` gains a `ShardOwnership` dependency and adds a WHERE-filter on the claim/enumeration query. Config flag `CONTROL_PLANE_SINGLE_POD` selects which implementation the container binds — already set to `true` in `.env`.

**Tech Stack:** Laravel 12, PHP 8.3, PostgreSQL 16 (`hashtextextended`), PHPUnit 11.

**Spec section coverage:** §12 (the whole section): partitioning by group_id (§12.1), lease-based ownership (§12.2), per-process limits (§12.3 — design pre-existed; the sharding just makes them per-pod meaningful), cold-start cost (§12.4 — `boot:converge` enumerates only owned chargers). §14 invariant (implicit): at most one process acts on a charger at a time — enforced by ownership filtering at the claim queries.

**Plans 1–4 prerequisites (already in `main`):** Full system, all 10 acceptance scenarios passing, 210 tests green. `shard_leases` table already exists from Plan 1 migration 10. `CONTROL_PLANE_SINGLE_POD` and `CONTROL_PLANE_POD_ID` env vars wired since Plan 2.

**Reference design:** [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](../specs/2026-05-11-ev-charger-control-plane-design.md). Section refs `§4.3` reference `spec.md` unless noted §D.x.

---

## What Plan 5 does NOT do

- **Multi-region.** Spec §12.5 explicitly out of scope. Plan 5 covers a single Postgres + multiple control-plane pods.
- **Rebalancing-on-scale-up beyond what TTL provides.** When pod count grows, new pods claim free shards over time; existing pods don't proactively drop. Spec §12.2 accepts both static and lease-based; the lease-based version handles join/leave gracefully through TTL alone.
- **Migration of the `Tests\Acceptance\` suite to multi-pod.** Acceptance tests stay single-pod (default `AllShardsOwnership`). Sharding is proven by feature tests.

---

## File map

**Domain — interface + simple "owns everything" implementation**
- `control-plane/app/Domain/Sharding/ShardOwnership.php` (interface)
- `control-plane/app/Domain/Sharding/AllShardsOwnership.php` (default impl)

**Infrastructure — lease-based ownership + claimer**
- `control-plane/app/Infrastructure/Persistence/Eloquent/Models/ShardLeaseModel.php`
- `control-plane/app/Infrastructure/Sharding/LeaseBasedShardOwnership.php`
- `control-plane/app/Infrastructure/Sharding/ShardClaimer.php`

**Console**
- `control-plane/app/Console/Commands/ShardClaim.php`

**Modifications**
- `control-plane/app/Infrastructure/Outbox/OutboxPoller.php` — inject `ShardOwnership`, filter claim by owned group IDs
- `control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php` — inject `ShardOwnership`, filter claim by owned group IDs
- `control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php` — inject `ShardOwnership`, filter claim by owned charger IDs
- `control-plane/app/Console/Commands/BootConverge.php` — enumerate only owned chargers
- `control-plane/app/Providers/DomainServiceProvider.php` — bind `ShardOwnership` based on `control_plane.single_pod` config; bind `LeaseBasedShardOwnership` + `ShardClaimer`
- `control-plane/config/control_plane.php` — already has `single_pod`, `pod_id`, `shard_count`, `shards.lease_ttl_seconds`, `shards.renew_interval_seconds`; no changes needed

**Tests**
- `control-plane/tests/Feature/Sharding/AllShardsOwnershipTest.php` — default impl returns everything
- `control-plane/tests/Feature/Sharding/LeaseBasedShardOwnershipTest.php` — owns groups/chargers whose hash matches owned shard IDs
- `control-plane/tests/Feature/Sharding/ShardClaimerTest.php` — initial claim, renewal, expired pickup, fair-share
- `control-plane/tests/Feature/Infrastructure/OutboxPollerShardedTest.php` — proves the poller skips non-owned outbox events
- `control-plane/tests/Feature/Sharding/MultiPodTest.php` — simulates two pods, asserts disjoint ownership and full coverage

---

## How to read this plan

Each task is one TDD cycle: failing test → implement → passing → commit. Code blocks are the exact code. Plan-1-style `Co-Authored-By` trailers are FORBIDDEN — match the project's clean single-line commit style.

The default `CONTROL_PLANE_SINGLE_POD=true` keeps Plans 1–4's acceptance suite working unchanged. Tests in this plan that need lease-based ownership instantiate `LeaseBasedShardOwnership` directly, bypassing the container default.

Run from `/Users/sebastian/Development/centerTraffic/`. Postgres + mock-ocpp-gateway up via `make up`.

---

# Phase A — Domain interface + AllShardsOwnership

### Task 1: ShardOwnership interface + AllShardsOwnership

**Files:**
- Create: `control-plane/app/Domain/Sharding/ShardOwnership.php`
- Create: `control-plane/app/Domain/Sharding/AllShardsOwnership.php`
- Test: `control-plane/tests/Feature/Sharding/AllShardsOwnershipTest.php`

`AllShardsOwnership` is the "single-pod sees everything" default. `ownedGroupIds()` returns all group UUIDs in the DB; `ownedChargerIds()` returns all charger UUIDs; `ownedShardIds()` returns the full shard range.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Sharding/AllShardsOwnershipTest.php`:

```php
<?php

namespace Tests\Feature\Sharding;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Sharding\AllShardsOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AllShardsOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_ownedGroupIds_returns_all_groups(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));

        $owned = (new AllShardsOwnership(shardCount: 256))->ownedGroupIds();

        $this->assertContains($g1->id->uuid, $owned);
        $this->assertContains($g2->id->uuid, $owned);
        $this->assertCount(2, $owned);
    }

    public function test_ownedChargerIds_returns_all_chargers(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $cA = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'a', 'sn-a', 32, false,
        ));
        $cB = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'b', 'sn-b', 32, false,
        ));

        $owned = (new AllShardsOwnership(shardCount: 256))->ownedChargerIds();

        $this->assertContains($cA->id->uuid, $owned);
        $this->assertContains($cB->id->uuid, $owned);
    }

    public function test_ownedShardIds_returns_full_range(): void
    {
        $shards = (new AllShardsOwnership(shardCount: 256))->ownedShardIds();
        $this->assertCount(256, $shards);
        $this->assertSame(0, $shards[0]);
        $this->assertSame(255, $shards[255]);
    }

    public function test_empty_db_returns_empty_arrays(): void
    {
        $own = new AllShardsOwnership(shardCount: 256);
        $this->assertSame([], $own->ownedGroupIds());
        $this->assertSame([], $own->ownedChargerIds());
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=AllShardsOwnershipTest
```

- [ ] **Step 3: ShardOwnership interface**

`control-plane/app/Domain/Sharding/ShardOwnership.php`:

```php
<?php

namespace App\Domain\Sharding;

/**
 * Decides which subset of the fleet this pod is responsible for (§12).
 *
 * Daemons (OutboxPoller, SchedulerSweeper, ReconcilerWorker, boot:converge) consult
 * this interface to filter their claim/enumeration queries. With `AllShardsOwnership`
 * the filter is a no-op (everything is owned). With `LeaseBasedShardOwnership` the pod
 * sees only groups whose hash falls into a shard it has currently leased.
 */
interface ShardOwnership
{
    /** @return string[] group UUIDs owned by this pod right now */
    public function ownedGroupIds(): array;

    /** @return string[] charger UUIDs in owned groups (used by reconciler claim) */
    public function ownedChargerIds(): array;

    /** @return int[] raw shard IDs (for diagnostics + the claimer) */
    public function ownedShardIds(): array;
}
```

- [ ] **Step 4: AllShardsOwnership**

`control-plane/app/Domain/Sharding/AllShardsOwnership.php`:

```php
<?php

namespace App\Domain\Sharding;

use Illuminate\Support\Facades\DB;

/**
 * Default implementation for single-pod deployments — pod owns the entire fleet.
 *
 * Despite the simple semantics, this still queries the DB so the result accurately
 * reflects "what exists right now". The daemons use these lists as IN-filters; an
 * empty DB legitimately yields empty lists (everything is owned, but there's nothing).
 */
final class AllShardsOwnership implements ShardOwnership
{
    public function __construct(private readonly int $shardCount) {}

    public function ownedGroupIds(): array
    {
        return DB::table('groups')->pluck('id')->all();
    }

    public function ownedChargerIds(): array
    {
        return DB::table('chargers')->pluck('id')->all();
    }

    public function ownedShardIds(): array
    {
        return range(0, $this->shardCount - 1);
    }
}
```

- [ ] **Step 5: Run passing + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=AllShardsOwnershipTest
git add control-plane/app/Domain/Sharding/ \
        control-plane/tests/Feature/Sharding/AllShardsOwnershipTest.php
git commit -m "feat(domain): add ShardOwnership interface and AllShardsOwnership default"
```

---

# Phase B — Lease-based ownership

### Task 2: ShardLeaseModel + LeaseBasedShardOwnership

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/ShardLeaseModel.php`
- Create: `control-plane/app/Infrastructure/Sharding/LeaseBasedShardOwnership.php`
- Test: `control-plane/tests/Feature/Sharding/LeaseBasedShardOwnershipTest.php`

`LeaseBasedShardOwnership` reads `shard_leases` to find currently-owned shard IDs (rows where `owner_pod = me AND expires_at > now()`), then maps to group UUIDs via SQL hash: `WHERE abs(hashtextextended(group_id::text, 0)) % shard_count IN (...)`.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Sharding/LeaseBasedShardOwnershipTest.php`:

```php
<?php

namespace Tests\Feature\Sharding;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Infrastructure\Sharding\LeaseBasedShardOwnership;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LeaseBasedShardOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function leaseShard(int $shardId, string $podId, ?CarbonImmutable $expiresAt = null): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => $shardId,
            'owner_pod'  => $podId,
            'expires_at' => $expiresAt ?? CarbonImmutable::now()->addMinute(),
            'renewed_at' => CarbonImmutable::now(),
        ]);
    }

    private function shardForGroup(string $groupId, int $shardCount = 256): int
    {
        $row = DB::select(
            'SELECT abs(hashtextextended(?::text, 0)) % ? AS shard',
            [$groupId, $shardCount],
        );
        return (int) $row[0]->shard;
    }

    public function test_no_leases_yields_empty_ownership(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);

        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
        $this->assertSame([], $own->ownedChargerIds());
    }

    public function test_leased_shard_yields_group_when_hash_matches(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-x', 32, false,
        ));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-a');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([$shardId], $own->ownedShardIds());
        $this->assertSame([$g->id->uuid], $own->ownedGroupIds());
        $this->assertSame([$c->id->uuid], $own->ownedChargerIds());
    }

    public function test_expired_lease_is_ignored(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-a', CarbonImmutable::now()->subSecond());

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
    }

    public function test_lease_owned_by_another_pod_is_ignored(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-OTHER');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
    }

    public function test_groups_in_unowned_shards_are_excluded(): void
    {
        // Create two groups with different hash → different shards. Lease only one.
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));

        $shard1 = $this->shardForGroup($g1->id->uuid);
        $shard2 = $this->shardForGroup($g2->id->uuid);

        // If both groups happen to hash to the same shard, regenerate one.
        // (For 2 UUIDs in 256 shards, collision is ~0.4%; in CI test isolation, just lease one and skip if they collide.)
        if ($shard1 === $shard2) {
            $this->markTestSkipped('rare hash collision between freshly generated UUIDs');
        }

        $this->leaseShard($shard1, 'pod-a');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $owned = $own->ownedGroupIds();
        $this->assertContains($g1->id->uuid, $owned);
        $this->assertNotContains($g2->id->uuid, $owned);
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=LeaseBasedShardOwnershipTest
```

- [ ] **Step 3: ShardLeaseModel**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/ShardLeaseModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ShardLeaseModel extends Model
{
    protected $table = 'shard_leases';
    protected $primaryKey = 'shard_id';
    protected $keyType = 'int';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'shard_id'   => 'integer',
        'expires_at' => 'datetime',
        'renewed_at' => 'datetime',
    ];
}
```

- [ ] **Step 4: LeaseBasedShardOwnership**

`control-plane/app/Infrastructure/Sharding/LeaseBasedShardOwnership.php`:

```php
<?php

namespace App\Infrastructure\Sharding;

use App\Domain\Sharding\ShardOwnership;
use Illuminate\Support\Facades\DB;

/**
 * Lease-based shard ownership (§12.2).
 *
 * Reads `shard_leases` to find shards currently owned by this pod (rows where
 * owner_pod = me AND expires_at > now()), then maps shards → groups → chargers via
 * Postgres `abs(hashtextextended(group_id::text, 0)) % shard_count`.
 *
 * Stateless: every call hits the DB. For hot paths, callers may cache results for a
 * short window (e.g. 1 s) — Plan 5 doesn't add caching because daemons tick at 1+ Hz
 * and the per-tick cost is one indexed `SELECT shard_id FROM shard_leases WHERE ...`.
 */
final class LeaseBasedShardOwnership implements ShardOwnership
{
    public function __construct(
        private readonly string $podId,
        private readonly int $shardCount,
    ) {}

    public function ownedShardIds(): array
    {
        return DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', now())
            ->pluck('shard_id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    public function ownedGroupIds(): array
    {
        $shards = $this->ownedShardIds();
        if (empty($shards)) return [];

        return DB::table('groups')
            ->whereRaw('abs(hashtextextended(id::text, 0)) % ? = ANY(?::int[])',
                [$this->shardCount, '{' . implode(',', $shards) . '}'])
            ->pluck('id')
            ->all();
    }

    public function ownedChargerIds(): array
    {
        $groupIds = $this->ownedGroupIds();
        if (empty($groupIds)) return [];

        return DB::table('chargers')
            ->whereIn('group_id', $groupIds)
            ->pluck('id')
            ->all();
    }
}
```

> **Note on the SQL**: `hashtextextended` is Postgres-native (since PG 11). The expression `abs(hashtextextended(id::text, 0)) % shard_count` is deterministic — same UUID always hashes to the same shard. We use the result as a comparison against the owned-shard set passed as a Postgres int array literal.

- [ ] **Step 5: Run passing + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=LeaseBasedShardOwnershipTest
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/ShardLeaseModel.php \
        control-plane/app/Infrastructure/Sharding/LeaseBasedShardOwnership.php \
        control-plane/tests/Feature/Sharding/LeaseBasedShardOwnershipTest.php
git commit -m "feat(infra): add LeaseBasedShardOwnership backed by shard_leases table"
```

---

# Phase C — ShardClaimer + shard:claim daemon

### Task 3: ShardClaimer

**Files:**
- Create: `control-plane/app/Infrastructure/Sharding/ShardClaimer.php`
- Test: `control-plane/tests/Feature/Sharding/ShardClaimerTest.php`

`ShardClaimer::tick()`:
1. Renew owned leases (`UPDATE shard_leases SET expires_at = now()+ttl WHERE owner_pod = me AND expires_at > now()`).
2. Compute fair-share target = `ceil(shardCount / activePeerCount)`.
3. If we own less than target, claim free or expired shards up to the difference: `INSERT ... ON CONFLICT (shard_id) DO UPDATE WHERE expires_at IS NULL OR expires_at <= now()`.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Sharding/ShardClaimerTest.php`:

```php
<?php

namespace Tests\Feature\Sharding;

use App\Infrastructure\Sharding\ShardClaimer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ShardClaimerTest extends TestCase
{
    use RefreshDatabase;

    private function claimer(string $podId, int $shardCount = 256, int $ttl = 30): ShardClaimer
    {
        return new ShardClaimer(podId: $podId, shardCount: $shardCount, leaseTtlSeconds: $ttl);
    }

    public function test_first_tick_claims_full_shard_space_when_alone(): void
    {
        $c = $this->claimer('pod-a');
        $c->tick();

        $owned = DB::table('shard_leases')->where('owner_pod', 'pod-a')->count();
        $this->assertSame(256, $owned, 'with only one pod, claim the whole space');
    }

    public function test_tick_renews_expiring_leases(): void
    {
        $c = $this->claimer('pod-a', ttl: 60);
        // Pre-insert a near-expired lease for pod-a.
        DB::table('shard_leases')->insert([
            'shard_id'   => 5,
            'owner_pod'  => 'pod-a',
            'expires_at' => CarbonImmutable::now()->addSecond(),
            'renewed_at' => CarbonImmutable::now()->subMinute(),
        ]);

        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 5)->first();
        $this->assertSame('pod-a', $row->owner_pod);
        $this->assertGreaterThan(
            CarbonImmutable::now()->addSeconds(30)->getTimestamp(),
            CarbonImmutable::parse($row->expires_at)->getTimestamp(),
            'renewal should extend expires_at by close to ttl',
        );
    }

    public function test_tick_picks_up_expired_leases_from_dead_pods(): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => 10,
            'owner_pod'  => 'pod-DEAD',
            'expires_at' => CarbonImmutable::now()->subSecond(),
            'renewed_at' => CarbonImmutable::now()->subMinute(),
        ]);

        $c = $this->claimer('pod-a');
        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 10)->first();
        $this->assertSame('pod-a', $row->owner_pod);
    }

    public function test_tick_does_not_steal_live_leases_from_other_pods(): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => 20,
            'owner_pod'  => 'pod-OTHER',
            'expires_at' => CarbonImmutable::now()->addMinute(),
            'renewed_at' => CarbonImmutable::now(),
        ]);

        $c = $this->claimer('pod-a');
        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 20)->first();
        $this->assertSame('pod-OTHER', $row->owner_pod,
            'must not steal a live lease from another pod');
    }

    public function test_fair_share_split_with_two_peers(): void
    {
        // Pre-populate pod-other with 128 leases.
        for ($i = 0; $i < 128; $i++) {
            DB::table('shard_leases')->insert([
                'shard_id'   => $i,
                'owner_pod'  => 'pod-other',
                'expires_at' => CarbonImmutable::now()->addMinute(),
                'renewed_at' => CarbonImmutable::now(),
            ]);
        }

        $c = $this->claimer('pod-a');
        $c->tick();

        $ownedByA = DB::table('shard_leases')
            ->where('owner_pod', 'pod-a')
            ->where('expires_at', '>', now())
            ->count();

        // pod-a should claim ceil(256/2) = 128 shards (its fair share).
        $this->assertSame(128, $ownedByA);
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ShardClaimerTest
```

- [ ] **Step 3: ShardClaimer**

`control-plane/app/Infrastructure/Sharding/ShardClaimer.php`:

```php
<?php

namespace App\Infrastructure\Sharding;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lease-based shard claiming + renewal (§12.2).
 *
 * One tick does TWO things in order:
 * 1. Renew owned leases (extend expires_at). Catches up if we were briefly behind.
 * 2. Claim free or expired shards up to fair-share: ceil(shardCount / activePeerCount).
 *
 * Atomic via Postgres `INSERT ... ON CONFLICT (shard_id) DO UPDATE WHERE …`. Multiple
 * pods racing for the same shard will produce exactly one winner — Postgres serializes
 * the conflict resolution.
 */
final class ShardClaimer
{
    public function __construct(
        private readonly string $podId,
        private readonly int $shardCount,
        private readonly int $leaseTtlSeconds,
    ) {}

    public function tick(): void
    {
        $now    = CarbonImmutable::now();
        $expiry = $now->addSeconds($this->leaseTtlSeconds);

        // 1. Renew owned leases.
        DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->update([
                'expires_at' => $expiry,
                'renewed_at' => $now,
            ]);

        // 2. Compute fair-share target.
        $activePeers = max(
            1,
            (int) DB::table('shard_leases')
                ->where('expires_at', '>', $now)
                ->distinct('owner_pod')
                ->count('owner_pod'),
        );
        // Ensure at least 1 (this pod even if it has nothing yet).
        $hasOwnedAny = DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->exists();
        if (!$hasOwnedAny) {
            $activePeers = max($activePeers, $activePeers); // visible note: counted distinct pods INCLUDING others; if I'm not yet there, I'm an additional candidate.
            $activePeers = max(1, $activePeers + ($hasOwnedAny ? 0 : 1));
        }
        $target = (int) ceil($this->shardCount / $activePeers);
        $currentlyOwned = (int) DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->count();

        $deficit = $target - $currentlyOwned;
        if ($deficit <= 0) return;

        // 3. Claim free or expired shards. Postgres `INSERT ... ON CONFLICT DO UPDATE WHERE`
        //    only steals shards whose expires_at <= now (or NULL — never-leased shard).
        DB::statement(<<<SQL
            WITH candidate_shards AS (
                SELECT s.shard_id
                FROM generate_series(0, ?) AS s(shard_id)
                LEFT JOIN shard_leases l ON l.shard_id = s.shard_id
                WHERE l.shard_id IS NULL
                   OR l.expires_at <= now()
                ORDER BY s.shard_id
                LIMIT ?
            )
            INSERT INTO shard_leases (shard_id, owner_pod, expires_at, renewed_at)
            SELECT cs.shard_id, ?, ?, ?
            FROM candidate_shards cs
            ON CONFLICT (shard_id) DO UPDATE
              SET owner_pod  = EXCLUDED.owner_pod,
                  expires_at = EXCLUDED.expires_at,
                  renewed_at = EXCLUDED.renewed_at
              WHERE shard_leases.expires_at <= now()
        SQL, [
            $this->shardCount - 1,
            $deficit,
            $this->podId,
            $expiry,
            $now,
        ]);
    }
}
```

- [ ] **Step 4: Run passing + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ShardClaimerTest
git add control-plane/app/Infrastructure/Sharding/ShardClaimer.php \
        control-plane/tests/Feature/Sharding/ShardClaimerTest.php
git commit -m "feat(infra): add ShardClaimer with renewal + fair-share claiming"
```

---

### Task 4: shard:claim artisan command

**Files:**
- Create: `control-plane/app/Console/Commands/ShardClaim.php`

Same shape as other daemon commands. Idle interval = `control_plane.shards.renew_interval_seconds` (10 s by default).

- [ ] **Step 1: Implement**

`control-plane/app/Console/Commands/ShardClaim.php`:

```php
<?php

namespace App\Console\Commands;

use App\Infrastructure\Sharding\ShardClaimer;
use Illuminate\Console\Command;

final class ShardClaim extends Command
{
    protected $signature = 'shard:claim';
    protected $description = 'Long-running daemon: renew + claim shard_leases for this pod';

    private bool $shouldShutdown = false;

    public function handle(ShardClaimer $claimer): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $intervalSec = (int) config('control_plane.shards.renew_interval_seconds', 10);

        $this->info("shard:claim started — renew every {$intervalSec}s");

        while (!$this->shouldShutdown) {
            try {
                $claimer->tick();
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
            }
            sleep($intervalSec);
        }

        $this->info('shard:claim shutting down cleanly');
        return self::SUCCESS;
    }
}
```

- [ ] **Step 2: Verify + commit**

```bash
cd control-plane && php artisan list | grep shard
git add control-plane/app/Console/Commands/ShardClaim.php
git commit -m "feat(console): add shard:claim daemon command"
```

---

# Phase D — Wire ShardOwnership into existing daemons

### Task 5: Inject ShardOwnership into OutboxPoller

**Files:**
- Modify: `control-plane/app/Infrastructure/Outbox/OutboxPoller.php`
- Modify: `control-plane/app/Providers/DomainServiceProvider.php` (extend binding)
- Test: `control-plane/tests/Feature/Infrastructure/OutboxPollerShardedTest.php`

Add a `ShardOwnership` constructor dependency to `OutboxPoller` and use `ownedGroupIds()` to filter the claim query.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/OutboxPollerShardedTest.php`:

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
use App\Domain\Rule\RuleType;
use App\Domain\Sharding\ShardOwnership;
use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OutboxPollerShardedTest extends TestCase
{
    use RefreshDatabase;

    public function test_poller_only_processes_outbox_events_for_owned_groups(): void
    {
        // Two groups, each with a rule writing one outbox event.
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
            ['target_charger_id' => $c2->id->uuid, 'amperes' => 7],
        ));

        // Bind a ShardOwnership that owns only g1.
        $this->app->bind(ShardOwnership::class, fn() => new class($g1->id->uuid) implements ShardOwnership {
            public function __construct(private readonly string $only) {}
            public function ownedGroupIds(): array { return [$this->only]; }
            public function ownedChargerIds(): array { return []; }
            public function ownedShardIds(): array { return []; }
        });

        $processed = $this->app->make(OutboxPoller::class)->tick();

        $this->assertSame(1, $processed, 'should process only g1\'s outbox event');

        // g1's event marked processed; g2's still pending.
        $this->assertSame(0, DB::table('outbox_events')
            ->where('group_id', $g1->id->uuid)->whereNull('processed_at')->count());
        $this->assertSame(1, DB::table('outbox_events')
            ->where('group_id', $g2->id->uuid)->whereNull('processed_at')->count());

        // g1 had its resolver run; g2 did not.
        $this->assertSame(5, (int) DB::table('desired_states')
            ->where('charger_id', $c1->id->uuid)->value('amperes'));
        $this->assertNull(DB::table('desired_states')
            ->where('charger_id', $c2->id->uuid)->value('amperes'));
    }

    public function test_poller_with_empty_ownership_processes_nothing(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g->id->uuid, 'c', 'sn', 32, false));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 5],
        ));

        $this->app->bind(ShardOwnership::class, fn() => new class implements ShardOwnership {
            public function ownedGroupIds(): array { return []; }
            public function ownedChargerIds(): array { return []; }
            public function ownedShardIds(): array { return []; }
        });

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(0, $processed);
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=OutboxPollerShardedTest
```

Expected: fails because `OutboxPoller` doesn't yet filter by shard ownership — both events get processed.

- [ ] **Step 3: Modify OutboxPoller**

Replace `control-plane/app/Infrastructure/Outbox/OutboxPoller.php` with:

```php
<?php

namespace App\Infrastructure\Outbox;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Sharding\ShardOwnership;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class OutboxPoller
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $ownedGroupIds = $this->shards->ownedGroupIds();
        if (empty($ownedGroupIds)) return 0;

        $touched = $this->db->transaction(function () use ($ownedGroupIds) {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM outbox_events
                WHERE processed_at IS NULL
                  AND group_id = ANY(?::uuid[])
                ORDER BY id
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedGroupIds) . '}', $this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('outbox_events')
                ->whereIn('id', $ids)
                ->update(['processed_at' => now()]);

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
                $this->log->error('outbox_poller:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return count($touched);
    }
}
```

- [ ] **Step 4: Update DomainServiceProvider binding for OutboxPoller**

Find the existing `OutboxPoller` binding and update it to inject `ShardOwnership`:

```php
        $this->app->bind(\App\Infrastructure\Outbox\OutboxPoller::class, function ($app) {
            return new \App\Infrastructure\Outbox\OutboxPoller(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                shards:    $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:       $app['log'],
                batchSize: $app['config']['control_plane.outbox.batch_size'],
            );
        });
```

- [ ] **Step 5: Default ShardOwnership binding (single-pod default)**

Also add at the top of `register()`:

```php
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
```

- [ ] **Step 6: Run passing + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter='OutboxPollerShardedTest|OutboxPollerTest'
git add control-plane/app/Infrastructure/Outbox/OutboxPoller.php \
        control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/tests/Feature/Infrastructure/OutboxPollerShardedTest.php
git commit -m "feat(infra): OutboxPoller filters by ShardOwnership.ownedGroupIds"
```

---

### Task 6: Inject ShardOwnership into SchedulerSweeper

**Files:**
- Modify: `control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php`
- Modify: `control-plane/app/Providers/DomainServiceProvider.php`

Same pattern as OutboxPoller. Filter the claim by `group_id = ANY(owned)`.

- [ ] **Step 1: Update SchedulerSweeper**

Replace `control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php`:

```php
<?php

namespace App\Infrastructure\Scheduler;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Sharding\ShardOwnership;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class SchedulerSweeper
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $ownedGroupIds = $this->shards->ownedGroupIds();
        if (empty($ownedGroupIds)) return 0;

        $touched = $this->db->transaction(function () use ($ownedGroupIds) {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM scheduled_reconciles
                WHERE fired_at IS NULL
                  AND fire_at <= now()
                  AND group_id = ANY(?::uuid[])
                ORDER BY fire_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedGroupIds) . '}', $this->batchSize]);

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

- [ ] **Step 2: Update DomainServiceProvider binding**

Find the existing `SchedulerSweeper` binding and update:

```php
        $this->app->bind(\App\Infrastructure\Scheduler\SchedulerSweeper::class, function ($app) {
            return new \App\Infrastructure\Scheduler\SchedulerSweeper(
                db:        $app[\Illuminate\Database\ConnectionInterface::class],
                resolve:   $app->make(\App\Application\Resolver\ResolveGroupAction::class),
                shards:    $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:       $app['log'],
                batchSize: $app['config']['control_plane.scheduler.batch_size'],
            );
        });
```

- [ ] **Step 3: Run existing scheduler tests still pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SchedulerSweeperTest
```

Expected: 5 tests still pass (the default `AllShardsOwnership` returns all groups so the filter is a no-op).

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Infrastructure/Scheduler/SchedulerSweeper.php \
        control-plane/app/Providers/DomainServiceProvider.php
git commit -m "feat(infra): SchedulerSweeper filters by ShardOwnership.ownedGroupIds"
```

---

### Task 7: Inject ShardOwnership into ReconcilerWorker

**Files:**
- Modify: `control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php`
- Modify: `control-plane/app/Providers/DomainServiceProvider.php`

Filter by `charger_id = ANY(owned charger IDs)`. Pattern matches the other two daemons.

- [ ] **Step 1: Update ReconcilerWorker**

Replace `control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php`:

```php
<?php

namespace App\Infrastructure\Reconciler;

use App\Application\Reconciler\ChargerTick;
use App\Domain\Common\ChargerId;
use App\Domain\Sharding\ShardOwnership;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class ReconcilerWorker
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ChargerTick $tick,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly string $workerId,
        private readonly int $concurrency = 50,
    ) {}

    public function tick(): int
    {
        $ownedChargerIds = $this->shards->ownedChargerIds();
        if (empty($ownedChargerIds)) return 0;

        $claims = $this->db->transaction(function () use ($ownedChargerIds) {
            $rows = $this->db->select(<<<SQL
                SELECT charger_id
                FROM charger_work_queue
                WHERE claimed_at IS NULL
                  AND (next_attempt_at IS NULL OR next_attempt_at <= now())
                  AND charger_id = ANY(?::uuid[])
                ORDER BY enqueued_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedChargerIds) . '}', $this->concurrency]);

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
            $this->db->table('charger_work_queue')
                ->where('charger_id', $chargerId)
                ->where('claimed_by', $this->workerId)
                ->where('dirty', false)
                ->delete();
        }
    }
}
```

- [ ] **Step 2: Update DomainServiceProvider binding**

```php
        $this->app->bind(\App\Infrastructure\Reconciler\ReconcilerWorker::class, function ($app) {
            return new \App\Infrastructure\Reconciler\ReconcilerWorker(
                db:          $app[\Illuminate\Database\ConnectionInterface::class],
                tick:        $app->make(\App\Application\Reconciler\ChargerTick::class),
                shards:      $app->make(\App\Domain\Sharding\ShardOwnership::class),
                log:         $app['log'],
                workerId:    $app['config']['control_plane.pod_id'] . ':worker',
                concurrency: $app['config']['control_plane.reconciler.concurrency'],
            );
        });
```

- [ ] **Step 3: Verify**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ReconcilerWorkerTest
```

Expected: existing 3 tests still pass (default AllShardsOwnership owns everything).

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Infrastructure/Reconciler/ReconcilerWorker.php \
        control-plane/app/Providers/DomainServiceProvider.php
git commit -m "feat(infra): ReconcilerWorker filters by ShardOwnership.ownedChargerIds"
```

---

### Task 8: BootConverge enumerates only owned chargers

**Files:**
- Modify: `control-plane/app/Console/Commands/BootConverge.php`

- [ ] **Step 1: Update BootConverge**

Replace `control-plane/app/Console/Commands/BootConverge.php`:

```php
<?php

namespace App\Console\Commands;

use App\Domain\Common\ChargerId;
use App\Domain\Sharding\ShardOwnership;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Console\Command;

final class BootConverge extends Command
{
    protected $signature = 'boot:converge';
    protected $description = 'One-shot: re-enqueue every owned charger to repair drift after a process restart (§9.4, §S10)';

    public function handle(
        WorkQueueRepository $workQueue,
        ShardOwnership $shards,
    ): int {
        $count = 0;
        foreach ($shards->ownedChargerIds() as $chargerIdStr) {
            $workQueue->enqueueOrMarkDirty(new ChargerId($chargerIdStr));
            $count++;
        }

        $this->info("boot:converge enqueued $count chargers");
        return self::SUCCESS;
    }
}
```

- [ ] **Step 2: Verify existing BootConverge tests still pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=BootConvergeTest
```

Expected: 2 tests still pass (default AllShardsOwnership returns all chargers).

- [ ] **Step 3: Commit**

```bash
git add control-plane/app/Console/Commands/BootConverge.php
git commit -m "feat(console): BootConverge enumerates only owned chargers"
```

---

# Phase E — Multi-pod proof

### Task 9: MultiPodTest — disjoint ownership + full coverage

**Files:**
- Create: `control-plane/tests/Feature/Sharding/MultiPodTest.php`

Two `LeaseBasedShardOwnership` + `ShardClaimer` instances simulate two pods. Verify:
- After both call `tick()`, the union of their owned shard IDs covers the full space.
- The intersection is empty (no shared ownership).
- When pod A's leases "expire" (manually decrement `expires_at`), pod B's next tick claims them.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Sharding/MultiPodTest.php`:

```php
<?php

namespace Tests\Feature\Sharding;

use App\Infrastructure\Sharding\LeaseBasedShardOwnership;
use App\Infrastructure\Sharding\ShardClaimer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MultiPodTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_pods_split_the_shard_space_disjointly(): void
    {
        $podA = new ShardClaimer(podId: 'pod-a', shardCount: 256, leaseTtlSeconds: 60);
        $podB = new ShardClaimer(podId: 'pod-b', shardCount: 256, leaseTtlSeconds: 60);

        // Both pods come online. First tick from each.
        $podA->tick();
        $podB->tick();

        $ownA = (new LeaseBasedShardOwnership('pod-a', 256))->ownedShardIds();
        $ownB = (new LeaseBasedShardOwnership('pod-b', 256))->ownedShardIds();

        // No overlap.
        $intersection = array_intersect($ownA, $ownB);
        $this->assertSame([], $intersection,
            'pod-a and pod-b must not own the same shard');

        // Union covers the full space.
        $union = array_unique(array_merge($ownA, $ownB));
        sort($union);
        $this->assertSame(range(0, 255), $union, 'all 256 shards must be claimed');

        // Each pod has approximately half (within +/- 1 due to ceil/integer arithmetic).
        $this->assertGreaterThanOrEqual(127, count($ownA));
        $this->assertLessThanOrEqual(129, count($ownA));
    }

    public function test_pod_b_picks_up_pod_a_shards_after_expiry(): void
    {
        // Pod A starts with all 256 shards.
        $podA = new ShardClaimer(podId: 'pod-a', shardCount: 256, leaseTtlSeconds: 60);
        $podA->tick();
        $this->assertSame(256, DB::table('shard_leases')->where('owner_pod', 'pod-a')->count());

        // Simulate pod A dying: manually expire all its leases.
        DB::table('shard_leases')
            ->where('owner_pod', 'pod-a')
            ->update(['expires_at' => CarbonImmutable::now()->subSecond()]);

        // Pod B ticks. Should pick up everything.
        $podB = new ShardClaimer(podId: 'pod-b', shardCount: 256, leaseTtlSeconds: 60);
        $podB->tick();

        $ownA = (new LeaseBasedShardOwnership('pod-a', 256))->ownedShardIds();
        $ownB = (new LeaseBasedShardOwnership('pod-b', 256))->ownedShardIds();
        $this->assertSame([], $ownA, 'pod-a leases all expired');
        $this->assertSame(256, count($ownB), 'pod-b picked up all 256 shards');
    }
}
```

- [ ] **Step 2: Run + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=MultiPodTest
git add control-plane/tests/Feature/Sharding/MultiPodTest.php
git commit -m "test(sharding): prove two pods split shard space disjointly + recovery"
```

---

# Phase F — Closeout

### Task 10: Run all suites + README + tag

**Files:**
- Modify: `/Users/sebastian/Development/centerTraffic/README.md`

- [ ] **Step 1: Run all suites**

```bash
cd /Users/sebastian/Development/centerTraffic
make test-unit
make test-feature
make test-acceptance
```

Expected:
- Unit: 79 (unchanged)
- Feature: 121 prior + (T1: 4 + T2: 5 + T3: 5 + T5: 2 + T9: 2) = ~139
- Acceptance: 10 (unchanged — still uses AllShardsOwnership default)

- [ ] **Step 2: Update README**

Update the "Plan status" section to mark Plan 5 complete:

```markdown
- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway
- ✅ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ✅ Plan 5 — Horizontal Sharding (this commit)
```

Update the Daemons block to include `shard:claim` (only for multi-pod) and mention `CONTROL_PLANE_SINGLE_POD=false`:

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

# Multi-pod deployments only — set CONTROL_PLANE_SINGLE_POD=false in .env:
php artisan shard:claim     # lease/renew shard ownership
```
```

- [ ] **Step 3: Commit + tag**

```bash
cd /Users/sebastian/Development/centerTraffic
git add README.md
git commit -m "docs: mark Plan 5 (Horizontal Sharding) complete"
git tag plan-5-complete
git log --oneline plan-4-complete..plan-5-complete | wc -l
```

---

# Self-Review (executed by plan author)

**1. Spec coverage:**

- §12.1 partition key: group ID — yes, `LeaseBasedShardOwnership::ownedGroupIds` is the central mapping ✔
- §12.2 lease-based ownership: `shard_leases` + ShardClaimer ✔
- §12.3 per-process limits: unchanged behavior; bounded work queue per pod via shard filtering ✔
- §12.4 cold start cost: `BootConverge` only enumerates owned chargers ✔
- §14 implicit invariant "at most one process acts on a charger at a time": enforced via `charger_id = ANY(owned)` filter in `ReconcilerWorker` + Postgres `FOR UPDATE SKIP LOCKED` ✔

**2. Placeholder scan:** none — all code blocks complete.

**3. Type consistency:**
- `ShardOwnership::ownedGroupIds(): array` — same in interface (T1), AllShardsOwnership (T1), LeaseBasedShardOwnership (T2), users (T5, T6) ✔
- `ShardOwnership::ownedChargerIds(): array` — same in interface, both impls, ReconcilerWorker (T7), BootConverge (T8) ✔
- `ShardClaimer::tick(): void` — same in T3 + T4 (artisan command) ✔
- `LeaseBasedShardOwnership(podId, shardCount)` constructor — same in T2 + T9 (multi-pod test) ✔
- `ShardClaimer(podId, shardCount, leaseTtlSeconds)` — same in T3 + T9 ✔

**4. Scope:** Plan 5 ends with a system that can run with `CONTROL_PLANE_SINGLE_POD=true` (Plans 1-4 behavior unchanged) OR with multiple pods dividing the fleet via lease-based ownership. Spec §12 is fully covered. ✔

---

## Notes for the implementing engineer

- **Why no acceptance test for multi-pod?** Acceptance tests stay single-pod (`AllShardsOwnership` default). Sharding's correctness is proven by the feature tests in Phase E. A multi-pod end-to-end test would require running TWO `control-plane` artisan-serve processes — out of scope for Plan 5 because the existing AcceptanceTestCase pumps daemons synchronously in one process.

- **Postgres hash function**: `hashtextextended(value, seed)` (PG 11+) returns int64, distributed uniformly. We take `abs(... % shard_count)` to fold to 0..255. Same value always produces the same shard.

- **Why `abs()` instead of `(... + shard_count) % shard_count`**: PHP modulo of negative numbers gives different results across languages; Postgres modulo of negative ints can yield negative results. `abs()` is unambiguous and the bias from `abs(INT_MIN)` is negligible for 256-shard distribution.

- **Fair-share math edge case**: when a new pod first appears, `activePeers` is 1 (only existing peers count). The pod claims `ceil(256/1) = 256` shards. The NEXT tick by an existing pod will see `activePeers = 2` and claim `ceil(256/2) = 128`. The first pod still owns 256 shards but doesn't release any until they expire — TTL handles the rebalance. Spec §12.2: "Rebalancing on scale-up requires draining + reassignment" — we accept this implicit behavior. The MultiPodTest specifically calls each claimer's tick to verify the steady-state.

- **The `single_pod` config flag**: tests rely on the default `CONTROL_PLANE_SINGLE_POD=true` (from `.env`) so `ShardOwnership` resolves to `AllShardsOwnership`. Plan 5's new tests that exercise `LeaseBasedShardOwnership` instantiate it directly with `new LeaseBasedShardOwnership(...)`, bypassing the container.
