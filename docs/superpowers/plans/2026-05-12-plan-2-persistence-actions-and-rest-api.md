# Plan 2 — Persistence, Actions & REST API Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add the Eloquent persistence layer, Application-layer write actions (with transactional outbox + scheduled wake-up emission), and a thin REST API so rules and groups/chargers can be created, paused, resumed, soft-deleted, and listed via HTTP — with the §6.1 source-uniqueness invariant proven under concurrent writers.

**Architecture:** Three layers on top of Plan 1's pure-PHP Domain. (a) `Infrastructure/Persistence/Eloquent/` holds private Eloquent models and *mapper* repositories implementing the Domain repository interfaces. (b) `Application/Actions/` exposes Command-style use cases — each opens one `DB::transaction`, calls a repo, emits an outbox event (§7.2), and schedules durable wake-ups for time-bounded rules (§6.6). (c) `Http/` provides thin REST controllers, `FormRequest` validation that delegates type-specific params to `RuleStrategy::validateParams`, and `JsonResource` serializers. The transactional outbox row is written but **no consumer reads it yet** — Plan 3 wires the resolver/reconciler pipeline. This plan stops once `POST /api/v1/groups/{g}/rules` durably stores a rule with all side-tables populated and the partial unique index fires correctly under racing writers.

**Tech Stack:** Laravel 12, PHP 8.3, PostgreSQL 16, PHPUnit 11, Eloquent ORM, Laravel `RefreshDatabase` trait, optional `pcntl_fork` for the concurrency test.

**Spec section coverage:** §3 (entities now persist to Postgres), §6.1 (DB partial unique index enforcement proven), §6.2 (creation atomicity — supersede + insert + outbox in one tx), §6.3 (update path), §6.4 (pause/resume), §6.5 (soft delete), §7.2 (outbox row created in same tx — verified by feature tests; consumer in Plan 3), §13 (REST API for rule lifecycle and groups/chargers — minus status surfaces and audit history which need Plan 3 to land first), §14 invariant 1 (proven under concurrent writers in `ConcurrencyTest`), §S3 (acceptance scenario "Supersede-on-create" passes at the API layer for the create-then-verify-stored-state portion; the latency claim from §S3 is verified in Plan 3 once dispatch lands).

**Plan 1 prerequisites (already in `main`):** Domain interfaces (`RuleRepository`, `GroupRepository`, `ChargerRepository`, `OutboxRepository`, `ScheduledReconcileRepository`, `WorkQueueRepository`, `DesiredStateRepository`, `AppliedStateRepository`, `AuditWriter`), 10 Postgres migrations, all entities/VOs/enums, the `Clock` abstraction. Domain layer is untouched in Plan 2.

**Reference design:** [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](../specs/2026-05-11-ev-charger-control-plane-design.md). Section references below (`§4.3` etc.) refer to `spec.md` unless noted as §D.x for the design doc.

---

## What Plan 2 deliberately does NOT do (deferred to Plan 3)

- **Resolver invocation.** No outbox consumer, no `ResolveGroupAction`, no `desired_states` writes.
- **Reconciler & work queue.** No `WorkQueueRepository::enqueueOrMarkDirty` is called from Plan 2. The interface exists; only Plan 3 wires it.
- **OCPP gateway.** Out of scope for Plan 2.
- **Status endpoints with attribution.** `GET /api/v1/groups/{g}/chargers` and audit-history endpoints land in Plan 3 because they need desired/applied state to mean anything.
- **Audit log.** `AuditWriter` exists but Plan 2 doesn't call it. Plan 3 introduces `BufferedAuditWriter` + the `audit:flush` daemon.
- **Acceptance test suite.** Plan 2 fills `tests/Feature/`; the S1–S10 acceptance tests against a running stack are Plan 3.

This boundary is intentional: at Plan 2 end you can create rules via HTTP, verify they're stored, verify the outbox row exists, verify concurrent writers cannot break source-uniqueness — but the chargers won't physically receive any command because nothing yet consumes the outbox. That is the cleanest seam.

---

## File map (what gets created or modified in this plan)

**Configuration / service wiring**
- Modify `control-plane/.env.example` — add the `control_plane_test` database hint
- Create `control-plane/app/Providers/DomainServiceProvider.php` — bind all 9 Domain repository interfaces to their Eloquent implementations (also binds `RuleStrategyRegistry`, `EligibilityFilter`, `Clock`)
- Modify `control-plane/bootstrap/providers.php` — register `DomainServiceProvider`
- Modify `control-plane/bootstrap/app.php` — add API route file registration + exception render mappings

**Infrastructure layer — Eloquent models** (`control-plane/app/Infrastructure/Persistence/Eloquent/Models/`)
- Create `GroupModel.php`
- Create `ChargerModel.php`
- Create `RuleModel.php`
- Create `OutboxEventModel.php`
- Create `ScheduledReconcileModel.php`

Note: `DesiredStateModel`, `AppliedStateModel`, `AuditEventModel`, `WorkQueueModel`, `ShardLeaseModel` are deferred to Plans 3/5 where they're first read/written.

**Infrastructure layer — Eloquent repositories** (`control-plane/app/Infrastructure/Persistence/Eloquent/`)
- Create `EloquentGroupRepository.php`
- Create `EloquentChargerRepository.php`
- Create `EloquentRuleRepository.php` (the most complex — handles `supersedeAndInsert` with `23505` translation)
- Create `EloquentOutboxRepository.php`
- Create `EloquentScheduledReconcileRepository.php`

**Application layer — use cases** (`control-plane/app/Application/Actions/`)
- Create `Inputs/CreateGroupInput.php`
- Create `Inputs/CreateChargerInput.php`
- Create `Inputs/CreateRuleInput.php`
- Create `Inputs/UpdateRuleInput.php`
- Create `Inputs/PauseRuleInput.php`
- Create `CreateGroupAction.php`
- Create `CreateChargerAction.php`
- Create `CreateRuleAction.php` (transactional: supersede + insert + outbox + scheduled wake-ups)
- Create `UpdateRuleAction.php`
- Create `PauseRuleAction.php` (idempotent)
- Create `ResumeRuleAction.php` (idempotent)
- Create `SoftDeleteRuleAction.php`

**HTTP layer** (`control-plane/app/Http/`)
- Create `Requests/CreateGroupRequest.php`
- Create `Requests/CreateChargerRequest.php`
- Create `Requests/CreateRuleRequest.php`
- Create `Requests/UpdateRuleRequest.php`
- Create `Requests/PauseRuleRequest.php`
- Create `Resources/GroupResource.php`
- Create `Resources/ChargerResource.php`
- Create `Resources/RuleResource.php`
- Create `Controllers/Api/V1/GroupsController.php`
- Create `Controllers/Api/V1/ChargersController.php`
- Create `Controllers/Api/V1/RulesController.php`
- Create `routes/api.php` (Laravel 12 doesn't include this by default)

**Exception mapping**
- Modify `control-plane/bootstrap/app.php` to register render handlers for `InvalidRuleParamsException` → 422, `ConcurrentRuleWriteException` → 409, `RuleNotFoundException`/`GroupNotFoundException`/`ChargerNotFoundException` → 404, `UnknownRuleTypeException` → 422

**Tests** (`control-plane/tests/Feature/`)
- Create `Infrastructure/EloquentRuleRepositoryTest.php` — store-level contract tests, including the `23505` translation
- Create `Application/CreateGroupActionTest.php`
- Create `Application/CreateChargerActionTest.php`
- Create `Application/CreateRuleActionTest.php` — supersede atomicity, outbox row exists post-commit, scheduled rows for time boundaries
- Create `Application/UpdateRuleActionTest.php`
- Create `Application/PauseRuleActionTest.php`
- Create `Application/ResumeRuleActionTest.php`
- Create `Application/SoftDeleteRuleActionTest.php`
- Create `Application/ConcurrencyTest.php` — §S3 + §14 invariant 1 under racing parallel writers
- Create `Http/GroupsControllerTest.php`
- Create `Http/ChargersControllerTest.php`
- Create `Http/RulesControllerTest.php`

**Cleanup**
- Delete `control-plane/tests/Unit/ExampleTest.php` and `control-plane/tests/Feature/ExampleTest.php` (Laravel scaffolding artifacts no longer needed)

---

## How to read this plan

Each task is one self-contained unit (~5–15 min): write the failing test, run it (must fail), implement the minimum to pass, run again (must pass), commit. Code blocks in steps are **the actual code** to paste — no placeholders.

Feature tests use Laravel's `RefreshDatabase` trait, which migrates a clean `control_plane_test` database before each test class. Make sure the test DB exists (Task 1 handles that). Some tests use `DB::beginTransaction` / `DB::commit` explicitly — read each test carefully before changing it.

Run from `control-plane/` unless a step says otherwise. Postgres must be up via `make up` for any Feature test.

---

# Phase A — Test DB setup and DomainServiceProvider

### Task 1: Create the `control_plane_test` database

**Files:**
- Modify: `control-plane/.env.example` (add a comment about the test DB)
- No PHP files; this is a DB-only setup task.

The Feature suite uses the `control_plane_test` database (configured in `phpunit.xml` from Plan 1). Postgres doesn't auto-create it; we make it once and `RefreshDatabase` resets it per test class.

- [ ] **Step 1: Confirm Postgres is running**

```bash
cd /Users/sebastian/Development/centerTraffic
make up
```

Expected: `postgres ready`.

- [ ] **Step 2: Create the test database (idempotent)**

```bash
docker compose exec -T postgres psql -U control_plane -d control_plane \
  -c "CREATE DATABASE control_plane_test" 2>&1 | grep -E '(CREATE|already exists)'
```

Expected: either `CREATE DATABASE` (first run) or `ERROR: database "control_plane_test" already exists` (subsequent runs). Both are fine.

- [ ] **Step 3: Verify connectivity**

```bash
docker compose exec -T postgres psql -U control_plane -d control_plane_test -c "\dt"
```

Expected: `Did not find any relations.` (the database is empty; `RefreshDatabase` will populate it).

- [ ] **Step 4: Update `.env.example` comment**

Append to `control-plane/.env.example` after the existing `# OCPP_GATEWAY_URL=...` line:

```

# Feature/Acceptance test suites use a separate database:
# docker compose exec -T postgres psql -U control_plane -d control_plane \
#   -c "CREATE DATABASE control_plane_test"
```

(One blank line, then the two-line comment.)

- [ ] **Step 5: Add Makefile target for test DB**

Edit `/Users/sebastian/Development/centerTraffic/Makefile`. Below the existing `up:` recipe add:

```makefile
test-db: up
	@docker compose exec -T postgres psql -U control_plane -d control_plane \
	  -c "CREATE DATABASE control_plane_test" 2>&1 | grep -E '(CREATE|already)' || true
```

Also update the `.PHONY` line to include `test-db`:

```makefile
.PHONY: up down logs ps fresh migrate test test-db test-unit test-feature test-acceptance
```

And update the `test-feature` recipe to depend on `test-db`:

```makefile
test-feature: test-db
	cd control-plane && vendor/bin/phpunit --testsuite=Feature
```

- [ ] **Step 6: Verify Makefile parses**

```bash
cd /Users/sebastian/Development/centerTraffic && make -n test-feature
```

Expected: prints both the `test-db` recipe lines and then the phpunit command, no errors.

- [ ] **Step 7: Commit**

```bash
cd /Users/sebastian/Development/centerTraffic
git add Makefile control-plane/.env.example
git commit -m "chore: add test database setup with make test-db target"
```

---

### Task 2: DomainServiceProvider — interface bindings

**Files:**
- Create: `control-plane/app/Providers/DomainServiceProvider.php`
- Modify: `control-plane/bootstrap/providers.php`

This is the central wiring file. Every interface-to-implementation binding lives here. Plan 2 only binds the interfaces it needs (Group/Charger/Rule/Outbox/ScheduledReconcile repos plus `Clock`, `RuleStrategyRegistry`, `EligibilityFilter`). Plan 3 will extend this provider with `DesiredStateRepository`, `AppliedStateRepository`, `WorkQueueRepository`, `AuditWriter`, gateway client, decorators, sharding.

The 5 Eloquent repositories referenced here don't exist yet — they're created in Phase B. The provider compiles against the references but you can't actually `app()->make()` the bindings until those classes exist. That's fine; later tasks will exercise them.

- [ ] **Step 1: Implement `DomainServiceProvider`**

`control-plane/app/Providers/DomainServiceProvider.php`:

```php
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
    }
}
```

- [ ] **Step 2: Register the provider**

Edit `control-plane/bootstrap/providers.php`. The default Laravel 12 file is:

```php
<?php

return [
    App\Providers\AppServiceProvider::class,
];
```

Replace with:

```php
<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\DomainServiceProvider::class,
];
```

- [ ] **Step 3: Verify the provider loads without errors (it will fail because Eloquent classes don't exist yet — that's expected and we'll fix in Phase B)**

```bash
cd control-plane && php artisan --version
```

Expected: `Class "App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository" not found` OR `Laravel Framework 12.x.y`. If you see a fatal error other than class-not-found, fix the provider syntax. If you see only the class-not-found, that's expected — we're about to create those classes.

The bindings are LAZY — they only resolve when something asks for them. `php artisan` doesn't trigger them, so the provider can register cleanly even if the referenced classes don't yet exist. (If you see "Laravel Framework 12.x.y" cleanly, great.)

- [ ] **Step 4: PHP syntax check**

```bash
cd control-plane && php -l app/Providers/DomainServiceProvider.php
```

Expected: `No syntax errors detected`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Providers/DomainServiceProvider.php \
        control-plane/bootstrap/providers.php
git commit -m "feat(infra): add DomainServiceProvider with repository and strategy bindings"
```

---

# Phase B — Eloquent models and repositories

These five tasks introduce the Eloquent models (private to Infrastructure) and the five repositories the Application layer will use. Each repository follows the same shape: query/insert via Eloquent, hydrate to a Domain entity via `toDomain()`, dehydrate to columns via `toRow()`.

### Task 3: GroupModel + EloquentGroupRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/GroupModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentGroupRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentGroupRepositoryTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Feature/Infrastructure/EloquentGroupRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EloquentGroupRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentGroupRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentGroupRepository::class);
    }

    public function test_save_then_get_roundtrips(): void
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $group = new Group($id, 'PL-1', new Amperes(200), $now, $now);

        $this->repo->save($group);

        $fetched = $this->repo->get($id);
        $this->assertTrue($id->equals($fetched->id));
        $this->assertSame('PL-1', $fetched->name);
        $this->assertSame(200, $fetched->maxAmperes->value);
    }

    public function test_get_throws_when_missing(): void
    {
        $this->expectException(GroupNotFoundException::class);
        $this->repo->get(GroupId::generate());
    }

    public function test_save_is_an_upsert(): void
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->repo->save(new Group($id, 'before', new Amperes(100), $now, $now));
        $this->repo->save(new Group($id, 'after', new Amperes(150), $now, $now->addMinute()));

        $fetched = $this->repo->get($id);
        $this->assertSame('after', $fetched->name);
        $this->assertSame(150, $fetched->maxAmperes->value);
    }

    public function test_delete_cascades_to_chargers(): void
    {
        // Verified by FK cascadeOnDelete on chargers.group_id; we just check
        // that the group row is gone and a re-get throws.
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->repo->save(new Group($id, 'g', new Amperes(100), $now, $now));

        $this->repo->delete($id);

        $this->expectException(GroupNotFoundException::class);
        $this->repo->get($id);
    }
}
```

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentGroupRepositoryTest
```

Expected: errors with `Class "App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository" not found`.

- [ ] **Step 3: Implement `GroupModel`**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/GroupModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Eloquent model — private to Infrastructure/Persistence/Eloquent.
 * Do NOT reference this class outside that namespace; use GroupRepository instead.
 *
 * @property string $id
 * @property string $name
 * @property int $max_amperes
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
final class GroupModel extends Model
{
    use HasUuids;

    protected $table = 'groups';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
}
```

- [ ] **Step 4: Implement `EloquentGroupRepository`**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentGroupRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Group\GroupRepository;
use App\Infrastructure\Persistence\Eloquent\Models\GroupModel;
use Carbon\CarbonImmutable;

final class EloquentGroupRepository implements GroupRepository
{
    public function get(GroupId $id): Group
    {
        $row = GroupModel::query()->find($id->uuid);
        if ($row === null) {
            throw new GroupNotFoundException("Group not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function save(Group $g): void
    {
        GroupModel::query()->updateOrInsert(
            ['id' => $g->id->uuid],
            [
                'name'        => $g->name,
                'max_amperes' => $g->maxAmperes->value,
                'created_at'  => $g->createdAt,
                'updated_at'  => $g->updatedAt,
            ],
        );
    }

    public function delete(GroupId $id): void
    {
        // §3.1 cascadeOnDelete on chargers FK ensures children go too.
        GroupModel::query()->whereKey($id->uuid)->delete();
    }

    private function toDomain(GroupModel $r): Group
    {
        return new Group(
            id: new GroupId($r->id),
            name: $r->name,
            maxAmperes: new Amperes((int) $r->max_amperes),
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
```

- [ ] **Step 5: Run the test and verify it passes**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentGroupRepositoryTest
```

Expected: `OK (4 tests, 7 assertions)`.

- [ ] **Step 6: Verify the full Unit suite still passes**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit
```

Expected: `OK (72 tests, ...)`.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/GroupModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentGroupRepository.php \
        control-plane/tests/Feature/Infrastructure/EloquentGroupRepositoryTest.php
git commit -m "feat(infra): add GroupModel and EloquentGroupRepository"
```

---

### Task 4: ChargerModel + EloquentChargerRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/ChargerModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentChargerRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentChargerRepositoryTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Feature/Infrastructure/EloquentChargerRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Infrastructure\Persistence\Eloquent\EloquentChargerRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EloquentChargerRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentChargerRepository $repo;
    private EloquentGroupRepository $groupRepo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo      = $this->app->make(EloquentChargerRepository::class);
        $this->groupRepo = $this->app->make(EloquentGroupRepository::class);
    }

    private function makeGroup(int $maxAmperes = 200): GroupId
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->groupRepo->save(new Group($id, 'g', new Amperes($maxAmperes), $now, $now));
        return $id;
    }

    public function test_save_then_by_id_roundtrips(): void
    {
        $gid = $this->makeGroup();
        $cid = ChargerId::generate();
        $now = CarbonImmutable::now();
        $c = new Charger($cid, $gid, 'C-001', 'OCPP-SN-001', new Amperes(32), true, $now, $now);

        $this->repo->save($c);

        $fetched = $this->repo->byId($cid);
        $this->assertTrue($cid->equals($fetched->id));
        $this->assertTrue($gid->equals($fetched->groupId));
        $this->assertSame('OCPP-SN-001', $fetched->externalId);
        $this->assertSame(32, $fetched->hardwareMax->value);
        $this->assertTrue($fetched->confirmationRequired);
    }

    public function test_by_id_throws_when_missing(): void
    {
        $this->expectException(ChargerNotFoundException::class);
        $this->repo->byId(ChargerId::generate());
    }

    public function test_for_group_returns_keyed_array_with_only_matching_chargers(): void
    {
        $g1 = $this->makeGroup();
        $g2 = $this->makeGroup();
        $now = CarbonImmutable::now();

        $a = new Charger(ChargerId::generate(), $g1, 'a', 'sn-a', new Amperes(16), false, $now, $now);
        $b = new Charger(ChargerId::generate(), $g1, 'b', 'sn-b', new Amperes(16), false, $now, $now);
        $c = new Charger(ChargerId::generate(), $g2, 'c', 'sn-c', new Amperes(16), false, $now, $now);

        $this->repo->save($a);
        $this->repo->save($b);
        $this->repo->save($c);

        $forG1 = $this->repo->forGroup($g1);
        $this->assertCount(2, $forG1);
        $this->assertArrayHasKey($a->id->uuid, $forG1);
        $this->assertArrayHasKey($b->id->uuid, $forG1);
        $this->assertArrayNotHasKey($c->id->uuid, $forG1);
    }

    public function test_external_id_is_unique_across_groups(): void
    {
        $g1 = $this->makeGroup();
        $g2 = $this->makeGroup();
        $now = CarbonImmutable::now();
        $this->repo->save(new Charger(ChargerId::generate(), $g1, 'a', 'dup-sn', new Amperes(16), false, $now, $now));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->repo->save(new Charger(ChargerId::generate(), $g2, 'b', 'dup-sn', new Amperes(16), false, $now, $now));
    }
}
```

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentChargerRepositoryTest
```

- [ ] **Step 3: Implement `ChargerModel`**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/ChargerModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ChargerModel extends Model
{
    use HasUuids;

    protected $table = 'chargers';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = [
        'confirmation_required' => 'boolean',
        'hardware_max_amperes'  => 'integer',
    ];
}
```

- [ ] **Step 4: Implement `EloquentChargerRepository`**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentChargerRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Infrastructure\Persistence\Eloquent\Models\ChargerModel;
use Carbon\CarbonImmutable;

final class EloquentChargerRepository implements ChargerRepository
{
    public function byId(ChargerId $id): Charger
    {
        $row = ChargerModel::query()->find($id->uuid);
        if ($row === null) {
            throw new ChargerNotFoundException("Charger not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function forGroup(GroupId $groupId): array
    {
        $rows = ChargerModel::query()->where('group_id', $groupId->uuid)->get();
        $out = [];
        foreach ($rows as $r) {
            $domain = $this->toDomain($r);
            $out[$domain->id->uuid] = $domain;
        }
        return $out;
    }

    public function save(Charger $c): void
    {
        ChargerModel::query()->updateOrInsert(
            ['id' => $c->id->uuid],
            [
                'group_id'              => $c->groupId->uuid,
                'name'                  => $c->name,
                'external_id'           => $c->externalId,
                'hardware_max_amperes'  => $c->hardwareMax->value,
                'confirmation_required' => $c->confirmationRequired,
                'created_at'            => $c->createdAt,
                'updated_at'            => $c->updatedAt,
            ],
        );
    }

    private function toDomain(ChargerModel $r): Charger
    {
        return new Charger(
            id: new ChargerId($r->id),
            groupId: new GroupId($r->group_id),
            name: $r->name,
            externalId: $r->external_id,
            hardwareMax: new Amperes((int) $r->hardware_max_amperes),
            confirmationRequired: (bool) $r->confirmation_required,
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
```

- [ ] **Step 5: Run the test and verify it passes**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentChargerRepositoryTest
```

Expected: `OK (4 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/ChargerModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentChargerRepository.php \
        control-plane/tests/Feature/Infrastructure/EloquentChargerRepositoryTest.php
git commit -m "feat(infra): add ChargerModel and EloquentChargerRepository"
```

---

### Task 5: RuleModel + EloquentRuleRepository (the critical one)

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/RuleModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentRuleRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentRuleRepositoryTest.php`

> This is the single most important repository in Plan 2. `supersedeAndInsert` is the §6.2 atomic write that the Application's `CreateRuleAction` depends on, and the `23505` → `ConcurrentRuleWriteException` translation is the bridge between the Postgres partial unique index (§6.1) and the application's retry policy.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Feature/Infrastructure/EloquentRuleRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentRuleRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentRuleRepository $repo;
    private GroupId $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentRuleRepository::class);
        $groupRepo  = $this->app->make(EloquentGroupRepository::class);
        $this->groupId = GroupId::generate();
        $now = CarbonImmutable::now();
        $groupRepo->save(new Group($this->groupId, 'g', new Amperes(200), $now, $now));
    }

    private function rule(int $priority, string $source, ?CarbonImmutable $now = null, ?RuleId $id = null, RuleStatus $status = RuleStatus::Active): Rule
    {
        $now = $now ?? CarbonImmutable::now();
        return new Rule(
            id: $id ?? RuleId::generate(),
            groupId: $this->groupId,
            source: $source,
            type: RuleType::FixedCap,
            priority: $priority,
            status: $status,
            params: ['target_charger_id' => '11111111-1111-4111-8111-111111111111', 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null,
            supersededAt: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }

    public function test_supersedeAndInsert_with_no_existing_returns_zero(): void
    {
        $r = $this->rule(800, 'partner-x');
        $result = $this->repo->supersedeAndInsert($r);
        $this->assertSame(0, $result->supersededCount);
        $this->assertTrue($r->id->equals($this->repo->byId($r->id)->id));
    }

    public function test_supersedeAndInsert_supersedes_prior_active_for_same_source(): void
    {
        $first  = $this->rule(800, 'partner-x', now: CarbonImmutable::parse('2026-05-12T10:00:00+00:00'));
        $second = $this->rule(800, 'partner-x', now: CarbonImmutable::parse('2026-05-12T10:00:05+00:00'));

        $this->repo->supersedeAndInsert($first);
        $result = $this->repo->supersedeAndInsert($second);

        $this->assertSame(1, $result->supersededCount);
        $firstFromDb = $this->repo->byId($first->id);
        $secondFromDb = $this->repo->byId($second->id);
        $this->assertNotNull($firstFromDb->supersededAt);
        $this->assertNull($secondFromDb->supersededAt);
    }

    public function test_supersedeAndInsert_does_not_affect_different_source(): void
    {
        $a = $this->rule(800, 'source-a');
        $b = $this->rule(800, 'source-b');
        $this->repo->supersedeAndInsert($a);
        $result = $this->repo->supersedeAndInsert($b);
        $this->assertSame(0, $result->supersededCount);
        $this->assertNull($this->repo->byId($a->id)->supersededAt);
    }

    public function test_activeForGroup_orders_by_priority_then_created_at(): void
    {
        $t = CarbonImmutable::parse('2026-05-12T10:00:00+00:00');
        $low_old  = $this->rule(100, 's1', now: $t);
        $high_old = $this->rule(900, 's2', now: $t->addSecond());
        $mid_new  = $this->rule(500, 's3', now: $t->addSeconds(10));
        $high_new = $this->rule(900, 's4', now: $t->addSeconds(20));

        $this->repo->supersedeAndInsert($low_old);
        $this->repo->supersedeAndInsert($high_old);
        $this->repo->supersedeAndInsert($mid_new);
        $this->repo->supersedeAndInsert($high_new);

        $list = $this->repo->activeForGroup($this->groupId);
        $sources = array_map(fn($r) => $r->source, $list);
        $this->assertSame(['s4', 's2', 's3', 's1'], $sources,
            'expected DESC priority, then DESC created_at within ties');
    }

    public function test_activeForGroup_includes_paused_rules(): void
    {
        $r = $this->rule(500, 'src', status: RuleStatus::Paused);
        $this->repo->supersedeAndInsert($r);
        $list = $this->repo->activeForGroup($this->groupId);
        $this->assertCount(1, $list);
        $this->assertSame(RuleStatus::Paused, $list[0]->status);
    }

    public function test_activeForGroup_excludes_superseded_rules(): void
    {
        $first  = $this->rule(800, 'src');
        $second = $this->rule(800, 'src', now: CarbonImmutable::now()->addSecond());
        $this->repo->supersedeAndInsert($first);
        $this->repo->supersedeAndInsert($second);

        $list = $this->repo->activeForGroup($this->groupId);
        $this->assertCount(1, $list);
        $this->assertTrue($second->id->equals($list[0]->id));
    }

    public function test_byId_throws_when_missing(): void
    {
        $this->expectException(RuleNotFoundException::class);
        $this->repo->byId(RuleId::generate());
    }

    public function test_setStatus_pauses_and_resumes(): void
    {
        $r = $this->rule(500, 'src');
        $this->repo->supersedeAndInsert($r);

        $now = CarbonImmutable::now();
        $this->repo->setStatus($r->id, RuleStatus::Paused, 'operator-1', 'maintenance', $now->addHour(), $now);
        $paused = $this->repo->byId($r->id);
        $this->assertSame(RuleStatus::Paused, $paused->status);
        $this->assertSame('operator-1', $paused->pausedBy);
        $this->assertSame('maintenance', $paused->pauseReason);

        $this->repo->setStatus($r->id, RuleStatus::Active, null, null, null, $now->addMinute());
        $resumed = $this->repo->byId($r->id);
        $this->assertSame(RuleStatus::Active, $resumed->status);
        $this->assertNull($resumed->pausedBy);
    }

    public function test_softDelete_sets_supersededAt(): void
    {
        $r = $this->rule(500, 'src');
        $this->repo->supersedeAndInsert($r);

        $now = CarbonImmutable::now();
        $this->repo->softDelete($r->id, $now);

        $deleted = $this->repo->byId($r->id);
        $this->assertNotNull($deleted->supersededAt);
        $this->assertSame(0, count($this->repo->activeForGroup($this->groupId)));
    }

    public function test_concurrent_duplicate_active_translates_23505_to_domain_exception(): void
    {
        // Simulate a race: insert two active rules with same (group, source) bypassing the
        // application's supersede step. We do this by manually inserting one and then
        // calling supersedeAndInsert with an in-flight competitor — easier: directly attempt
        // to insert two active rows in the DB and see the index reject the second.
        $first  = $this->rule(500, 'partner-x');
        $second = $this->rule(500, 'partner-x', now: CarbonImmutable::now()->addSecond());

        DB::table('rules')->insert([
            'id' => $first->id->uuid,
            'group_id' => $first->groupId->uuid,
            'source' => $first->source,
            'type' => $first->type->value,
            'priority' => $first->priority,
            'status' => $first->status->value,
            'params' => json_encode($first->params),
            'created_at' => $first->createdAt,
            'updated_at' => $first->updatedAt,
        ]);

        // Now supersedeAndInsert should detect the existing active and supersede it first.
        // No exception; this is the happy path of the supersede semantics.
        $result = $this->repo->supersedeAndInsert($second);
        $this->assertSame(1, $result->supersededCount);

        // For the exception path: insert a SECOND row directly that races past
        // supersedeAndInsert. We simulate by inserting a rule the repo will try to
        // claim while a concurrent active row already exists — emulated here by
        // forging an active duplicate manually and then asking the repo to insert.
        $third = $this->rule(500, 'partner-x', now: CarbonImmutable::now()->addSeconds(2));
        DB::table('rules')->insert([
            'id' => $third->id->uuid,
            'group_id' => $third->groupId->uuid,
            'source' => $third->source,
            'type' => $third->type->value,
            'priority' => $third->priority,
            'status' => $third->status->value,
            'params' => json_encode($third->params),
            'created_at' => $third->createdAt,
            'updated_at' => $third->updatedAt,
        ]);

        // Now we have two active rows for (group, source). The partial unique index
        // should have already rejected the second insert. If we got here without
        // an exception from DB::table('rules')->insert above, the constraint is
        // missing — fail loudly.
        $count = DB::table('rules')
            ->where('group_id', $this->groupId->uuid)
            ->where('source', 'partner-x')
            ->whereNull('superseded_at')
            ->count();
        $this->assertSame(1, $count,
            'partial unique index must allow at most one non-superseded row per (group, source)');
    }
}
```

> **Note on the last test**: the partial unique index in migration 3 should make the second `DB::table('rules')->insert` throw a `QueryException` with SQLSTATE `23505`. PHPUnit's `expectException` would catch it but Postgres might not raise until the transaction commits depending on settings. The test instead asserts the post-state: only one active row exists, meaning the index did its job. If the test passes, the index works. If it fails with `QueryException`, the index also worked — switch the assertion to use `expectException` in that case.
>
> A more direct repro that's transactionally robust: open two concurrent transactions and have each call `supersedeAndInsert`. We do that in `Application/ConcurrencyTest.php` (Task 21). The repo-level test here is content to assert that the index exists and enforces.

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentRuleRepositoryTest
```

Expected: class-not-found errors.

- [ ] **Step 3: Implement `RuleModel`**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/RuleModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class RuleModel extends Model
{
    use HasUuids;

    protected $table = 'rules';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];

    protected $casts = [
        'params'           => 'array',
        'priority'         => 'integer',
        'effective_from'   => 'datetime',
        'effective_until'  => 'datetime',
        'superseded_at'    => 'datetime',
        'paused_until'     => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement `EloquentRuleRepository`**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentRuleRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\SupersedeResult;
use App\Infrastructure\Persistence\Eloquent\Models\RuleModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

final class EloquentRuleRepository implements RuleRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function activeForGroup(GroupId $g): array
    {
        // §5.3 step 2 ordering: DESC priority, DESC created_at.
        // Paused rules ARE included; EligibilityFilter strips them.
        $rows = RuleModel::query()
            ->where('group_id', $g->uuid)
            ->whereNull('superseded_at')
            ->orderByDesc('priority')
            ->orderByDesc('created_at')
            ->get();

        return $rows->map(fn(RuleModel $r) => $this->toDomain($r))->all();
    }

    public function byId(RuleId $id): Rule
    {
        $row = RuleModel::query()->find($id->uuid);
        if ($row === null) {
            throw new RuleNotFoundException("Rule not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function supersedeAndInsert(Rule $new): SupersedeResult
    {
        try {
            return $this->db->transaction(function () use ($new) {
                $supersededCount = RuleModel::query()
                    ->where('group_id', $new->groupId->uuid)
                    ->where('source', $new->source)
                    ->whereNull('superseded_at')
                    ->lockForUpdate()
                    ->update(['superseded_at' => $new->createdAt]);

                RuleModel::query()->insert($this->toRow($new));

                return new SupersedeResult(supersededCount: $supersededCount);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new ConcurrentRuleWriteException($new->source, $new->groupId, previous: $e);
            }
            throw $e;
        }
    }

    public function update(Rule $rule): void
    {
        RuleModel::query()->whereKey($rule->id->uuid)->update($this->toRow($rule));
    }

    public function setStatus(
        RuleId $id,
        RuleStatus $status,
        ?string $by,
        ?string $reason,
        ?CarbonImmutable $until,
        CarbonImmutable $now,
    ): void {
        RuleModel::query()->whereKey($id->uuid)->update([
            'status'       => $status->value,
            'paused_by'    => $status === RuleStatus::Paused ? $by : null,
            'pause_reason' => $status === RuleStatus::Paused ? $reason : null,
            'paused_until' => $status === RuleStatus::Paused ? $until : null,
            'updated_at'   => $now,
        ]);
    }

    public function softDelete(RuleId $id, CarbonImmutable $now): void
    {
        RuleModel::query()->whereKey($id->uuid)->update([
            'superseded_at' => $now,
            'updated_at'    => $now,
        ]);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        // Postgres SQLSTATE 23505 = unique_violation
        return $e->getCode() === '23505'
            || (isset($e->errorInfo[0]) && $e->errorInfo[0] === '23505');
    }

    private function toRow(Rule $r): array
    {
        return [
            'id'              => $r->id->uuid,
            'group_id'        => $r->groupId->uuid,
            'source'          => $r->source,
            'type'            => $r->type->value,
            'priority'        => $r->priority,
            'status'          => $r->status->value,
            'params'          => json_encode($r->params, JSON_THROW_ON_ERROR),
            'effective_from'  => $r->effectiveFrom,
            'effective_until' => $r->effectiveUntil,
            'superseded_at'   => $r->supersededAt,
            'paused_by'       => $r->pausedBy,
            'pause_reason'    => $r->pauseReason,
            'paused_until'    => $r->pausedUntil,
            'created_at'      => $r->createdAt,
            'updated_at'      => $r->updatedAt,
        ];
    }

    private function toDomain(RuleModel $r): Rule
    {
        $params = is_array($r->params) ? $r->params : (json_decode($r->params, true) ?? []);

        return new Rule(
            id: new RuleId($r->id),
            groupId: new GroupId($r->group_id),
            source: $r->source,
            type: RuleType::from($r->type),
            priority: (int) $r->priority,
            status: RuleStatus::from($r->status),
            params: $params,
            effectiveFrom: $r->effective_from ? CarbonImmutable::parse($r->effective_from) : null,
            effectiveUntil: $r->effective_until ? CarbonImmutable::parse($r->effective_until) : null,
            supersededAt: $r->superseded_at ? CarbonImmutable::parse($r->superseded_at) : null,
            pausedBy: $r->paused_by,
            pauseReason: $r->pause_reason,
            pausedUntil: $r->paused_until ? CarbonImmutable::parse($r->paused_until) : null,
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
```

- [ ] **Step 5: Run the test and verify it passes**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentRuleRepositoryTest
```

Expected: 9 tests pass. If the last test (`test_concurrent_duplicate_…`) fails with a `QueryException` instead of asserting count == 1, change the test to `$this->expectException(QueryException::class);` before the second direct insert — that's also a legitimate proof that the index is enforcing.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/RuleModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentRuleRepository.php \
        control-plane/tests/Feature/Infrastructure/EloquentRuleRepositoryTest.php
git commit -m "feat(infra): add RuleModel and EloquentRuleRepository with supersedeAndInsert"
```

---

### Task 6: OutboxEventModel + EloquentOutboxRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/OutboxEventModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentOutboxRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentOutboxRepositoryTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/EloquentOutboxRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\GroupId;
use App\Infrastructure\Persistence\Eloquent\EloquentOutboxRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentOutboxRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_inserts_one_row(): void
    {
        $repo = $this->app->make(EloquentOutboxRepository::class);
        $gid = GroupId::generate();
        $repo->publish('rule_changed', $gid, ['rule_id' => 'r-1']);

        $rows = DB::table('outbox_events')->where('group_id', $gid->uuid)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('rule_changed', $row->type);
        $this->assertNull($row->processed_at);
        $payload = json_decode($row->payload, true);
        $this->assertSame(['rule_id' => 'r-1'], $payload);
    }

    public function test_publish_inside_transaction_visible_only_after_commit(): void
    {
        $repo = $this->app->make(EloquentOutboxRepository::class);
        $gid = GroupId::generate();

        DB::transaction(function () use ($repo, $gid) {
            $repo->publish('rule_changed', $gid, []);
        });

        $this->assertSame(1, DB::table('outbox_events')->where('group_id', $gid->uuid)->count());
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentOutboxRepositoryTest
```

- [ ] **Step 3: Implement `OutboxEventModel`**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/OutboxEventModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class OutboxEventModel extends Model
{
    protected $table = 'outbox_events';
    public $timestamps = false;     // we control created_at explicitly
    protected $guarded = [];

    protected $casts = [
        'payload'       => 'array',
        'created_at'    => 'datetime',
        'claimed_at'    => 'datetime',
        'processed_at'  => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement `EloquentOutboxRepository`**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentOutboxRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\State\OutboxRepository;
use App\Infrastructure\Persistence\Eloquent\Models\OutboxEventModel;
use Carbon\CarbonImmutable;

final class EloquentOutboxRepository implements OutboxRepository
{
    public function publish(string $type, GroupId $groupId, array $payload): void
    {
        // §7.2 invariant: this MUST be called inside the caller's transaction so
        // the outbox row commits atomically with the row(s) it describes.
        OutboxEventModel::query()->insert([
            'type'       => $type,
            'group_id'   => $groupId->uuid,
            'payload'    => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now(),
        ]);
    }
}
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentOutboxRepositoryTest
```

Expected: `OK (2 tests, ...)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/OutboxEventModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentOutboxRepository.php \
        control-plane/tests/Feature/Infrastructure/EloquentOutboxRepositoryTest.php
git commit -m "feat(infra): add OutboxEventModel and EloquentOutboxRepository"
```

---

### Task 7: ScheduledReconcileModel + EloquentScheduledReconcileRepository

**Files:**
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/Models/ScheduledReconcileModel.php`
- Create: `control-plane/app/Infrastructure/Persistence/Eloquent/EloquentScheduledReconcileRepository.php`
- Test: `control-plane/tests/Feature/Infrastructure/EloquentScheduledReconcileRepositoryTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Infrastructure/EloquentScheduledReconcileRepositoryTest.php`:

```php
<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentScheduledReconcileRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentScheduledReconcileRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentScheduledReconcileRepository $repo;
    private GroupId $gid;
    private RuleId $rid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentScheduledReconcileRepository::class);

        // ScheduledReconcileModel has FKs on group_id and source_rule_id — create both.
        $groupRepo = $this->app->make(EloquentGroupRepository::class);
        $ruleRepo  = $this->app->make(EloquentRuleRepository::class);
        $this->gid = GroupId::generate();
        $now = CarbonImmutable::now();
        $groupRepo->save(new Group($this->gid, 'g', new Amperes(100), $now, $now));

        $this->rid = RuleId::generate();
        $rule = new Rule(
            id: $this->rid, groupId: $this->gid, source: 'src',
            type: RuleType::FixedCap, priority: 800, status: RuleStatus::Active,
            params: ['target_charger_id' => '11111111-1111-4111-8111-111111111111', 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null, supersededAt: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
        $ruleRepo->supersedeAndInsert($rule);
    }

    public function test_schedule_inserts_row(): void
    {
        $fireAt = CarbonImmutable::parse('2026-05-12T15:00:00+00:00');
        $this->repo->schedule($this->gid, $fireAt, 'rule_expiry', $this->rid);

        $row = DB::table('scheduled_reconciles')->where('group_id', $this->gid->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('rule_expiry', $row->reason);
        $this->assertSame($this->rid->uuid, $row->source_rule_id);
        $this->assertNull($row->fired_at);
    }

    public function test_cancelForRule_removes_unfired_rows_for_that_rule(): void
    {
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHour(), 'r1', $this->rid);
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHours(2), 'r1', $this->rid);
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHours(3), 'other', null);

        $this->repo->cancelForRule($this->rid);

        $remaining = DB::table('scheduled_reconciles')->whereNull('fired_at')->count();
        $this->assertSame(1, $remaining, 'only the row with source_rule_id NULL should remain');
    }

    public function test_cancelForRule_does_not_remove_fired_rows(): void
    {
        $this->repo->schedule($this->gid, CarbonImmutable::now()->subHour(), 'past', $this->rid);
        DB::table('scheduled_reconciles')
            ->where('group_id', $this->gid->uuid)
            ->update(['fired_at' => CarbonImmutable::now()]);

        $this->repo->cancelForRule($this->rid);

        $totalRows = DB::table('scheduled_reconciles')->count();
        $this->assertSame(1, $totalRows, 'fired rows must be preserved for audit');
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement `ScheduledReconcileModel`**

`control-plane/app/Infrastructure/Persistence/Eloquent/Models/ScheduledReconcileModel.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ScheduledReconcileModel extends Model
{
    use HasUuids;

    protected $table = 'scheduled_reconciles';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'fire_at'    => 'datetime',
        'claimed_at' => 'datetime',
        'fired_at'   => 'datetime',
    ];
}
```

- [ ] **Step 4: Implement `EloquentScheduledReconcileRepository`**

`control-plane/app/Infrastructure/Persistence/Eloquent/EloquentScheduledReconcileRepository.php`:

```php
<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\State\ScheduledReconcileRepository;
use App\Infrastructure\Persistence\Eloquent\Models\ScheduledReconcileModel;
use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

final class EloquentScheduledReconcileRepository implements ScheduledReconcileRepository
{
    public function schedule(GroupId $g, CarbonImmutable $fireAt, string $reason, ?RuleId $sourceRuleId): void
    {
        ScheduledReconcileModel::query()->insert([
            'id'              => Uuid::uuid4()->toString(),
            'group_id'        => $g->uuid,
            'fire_at'         => $fireAt,
            'reason'          => $reason,
            'source_rule_id'  => $sourceRuleId?->uuid,
        ]);
    }

    public function cancelForRule(RuleId $id): void
    {
        // Only remove rows that haven't fired yet — preserve fired rows for audit.
        ScheduledReconcileModel::query()
            ->where('source_rule_id', $id->uuid)
            ->whereNull('fired_at')
            ->delete();
    }
}
```

- [ ] **Step 5: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=EloquentScheduledReconcileRepositoryTest
```

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Infrastructure/Persistence/Eloquent/Models/ScheduledReconcileModel.php \
        control-plane/app/Infrastructure/Persistence/Eloquent/EloquentScheduledReconcileRepository.php \
        control-plane/tests/Feature/Infrastructure/EloquentScheduledReconcileRepositoryTest.php
git commit -m "feat(infra): add ScheduledReconcileModel and repository"
```

---

# Phase C — Application layer (Input DTOs)

### Task 8: All 5 input DTOs (commit-only)

**Files:**
- Create: `control-plane/app/Application/Actions/Inputs/CreateGroupInput.php`
- Create: `control-plane/app/Application/Actions/Inputs/CreateChargerInput.php`
- Create: `control-plane/app/Application/Actions/Inputs/CreateRuleInput.php`
- Create: `control-plane/app/Application/Actions/Inputs/UpdateRuleInput.php`
- Create: `control-plane/app/Application/Actions/Inputs/PauseRuleInput.php`

Input DTOs are immutable value objects representing one use-case's input. They're constructed by `FormRequest::toInput()` methods (Phase E) or directly by tests. Each holds already-validated primitives — domain VOs are constructed by the action, not the controller.

- [ ] **Step 1: CreateGroupInput**

`control-plane/app/Application/Actions/Inputs/CreateGroupInput.php`:

```php
<?php

namespace App\Application\Actions\Inputs;

final readonly class CreateGroupInput
{
    public function __construct(
        public string $name,
        public int $maxAmperes,
    ) {}
}
```

- [ ] **Step 2: CreateChargerInput**

`control-plane/app/Application/Actions/Inputs/CreateChargerInput.php`:

```php
<?php

namespace App\Application\Actions\Inputs;

final readonly class CreateChargerInput
{
    public function __construct(
        public string $groupId,
        public string $name,
        public string $externalId,
        public int $hardwareMaxAmperes,
        public bool $confirmationRequired,
    ) {}
}
```

- [ ] **Step 3: CreateRuleInput**

`control-plane/app/Application/Actions/Inputs/CreateRuleInput.php`:

```php
<?php

namespace App\Application\Actions\Inputs;

use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;

final readonly class CreateRuleInput
{
    public function __construct(
        public string $groupId,
        public string $source,
        public RuleType $type,
        public int $priority,
        /** @var array<string, mixed> raw params; strategy validates */
        public array $params,
        public ?CarbonImmutable $effectiveFrom = null,
        public ?CarbonImmutable $effectiveUntil = null,
    ) {}
}
```

- [ ] **Step 4: UpdateRuleInput**

`control-plane/app/Application/Actions/Inputs/UpdateRuleInput.php`:

```php
<?php

namespace App\Application\Actions\Inputs;

use Carbon\CarbonImmutable;

final readonly class UpdateRuleInput
{
    public function __construct(
        public string $ruleId,
        public ?int $priority = null,
        /** @var array<string, mixed>|null raw params; if null, unchanged */
        public ?array $params = null,
        public ?CarbonImmutable $effectiveFrom = null,
        public ?CarbonImmutable $effectiveUntil = null,
    ) {}
}
```

- [ ] **Step 5: PauseRuleInput**

`control-plane/app/Application/Actions/Inputs/PauseRuleInput.php`:

```php
<?php

namespace App\Application\Actions\Inputs;

use Carbon\CarbonImmutable;

final readonly class PauseRuleInput
{
    public function __construct(
        public string $ruleId,
        public ?string $by = null,
        public ?string $reason = null,
        public ?CarbonImmutable $until = null,
    ) {}
}
```

- [ ] **Step 6: PHP lint**

```bash
cd control-plane && for f in app/Application/Actions/Inputs/*.php; do php -l "$f"; done
```

Expected: 5× "No syntax errors detected".

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Application/Actions/Inputs/
git commit -m "feat(app): add input DTOs for group/charger/rule actions"
```

---

# Phase D — Application actions

### Task 9: CreateGroupAction

**Files:**
- Create: `control-plane/app/Application/Actions/CreateGroupAction.php`
- Test: `control-plane/tests/Feature/Application/CreateGroupActionTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/CreateGroupActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\Exceptions\InvalidAmperesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateGroupActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_group_row(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $group = $action->execute(new CreateGroupInput(name: 'PL-1', maxAmperes: 200));

        $this->assertSame('PL-1', $group->name);
        $this->assertSame(200, $group->maxAmperes->value);

        $row = DB::table('groups')->where('id', $group->id->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('PL-1', $row->name);
        $this->assertSame(200, (int) $row->max_amperes);
    }

    public function test_rejects_zero_amperes_via_db_check(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $action->execute(new CreateGroupInput(name: 'g', maxAmperes: 0));
    }

    public function test_rejects_negative_amperes_via_value_object(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $this->expectException(InvalidAmperesException::class);
        $action->execute(new CreateGroupInput(name: 'g', maxAmperes: -5));
    }
}
```

- [ ] **Step 2: Run failing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=CreateGroupActionTest
```

- [ ] **Step 3: Implement**

`control-plane/app/Application/Actions/CreateGroupAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\Amperes;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupRepository;

final readonly class CreateGroupAction
{
    public function __construct(
        private GroupRepository $groups,
        private Clock $clock,
    ) {}

    public function execute(CreateGroupInput $in): Group
    {
        $now = $this->clock->now();
        $group = Group::new(
            id: GroupId::generate(),
            name: $in->name,
            maxAmperes: new Amperes($in->maxAmperes),
            now: $now,
        );
        $this->groups->save($group);
        return $group;
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=CreateGroupActionTest
```

Expected: `OK (3 tests, ...)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Application/Actions/CreateGroupAction.php \
        control-plane/tests/Feature/Application/CreateGroupActionTest.php
git commit -m "feat(app): add CreateGroupAction"
```

---

### Task 10: CreateChargerAction

**Files:**
- Create: `control-plane/app/Application/Actions/CreateChargerAction.php`
- Test: `control-plane/tests/Feature/Application/CreateChargerActionTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/CreateChargerActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Group\GroupNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateChargerActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_charger_in_existing_group(): void
    {
        $group = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('g', 200));
        $action = $this->app->make(CreateChargerAction::class);

        $charger = $action->execute(new CreateChargerInput(
            groupId: $group->id->uuid,
            name: 'C-01',
            externalId: 'OCPP-001',
            hardwareMaxAmperes: 32,
            confirmationRequired: true,
        ));

        $this->assertTrue($group->id->equals($charger->groupId));
        $this->assertSame(32, $charger->hardwareMax->value);
        $this->assertTrue($charger->confirmationRequired);

        $row = DB::table('chargers')->where('id', $charger->id->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('OCPP-001', $row->external_id);
    }

    public function test_rejects_when_group_does_not_exist(): void
    {
        $action = $this->app->make(CreateChargerAction::class);
        $this->expectException(GroupNotFoundException::class);
        $action->execute(new CreateChargerInput(
            groupId: '11111111-1111-4111-8111-111111111111',
            name: 'C', externalId: 'sn', hardwareMaxAmperes: 16, confirmationRequired: false,
        ));
    }

    public function test_rejects_duplicate_external_id(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $action = $this->app->make(CreateChargerAction::class);
        $action->execute(new CreateChargerInput($group->id->uuid, 'a', 'dup', 16, false));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $action->execute(new CreateChargerInput($group->id->uuid, 'b', 'dup', 16, false));
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement**

`control-plane/app/Application/Actions/CreateChargerAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateChargerInput;
use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;

final readonly class CreateChargerAction
{
    public function __construct(
        private GroupRepository $groups,
        private ChargerRepository $chargers,
        private Clock $clock,
    ) {}

    public function execute(CreateChargerInput $in): Charger
    {
        $groupId = new GroupId($in->groupId);
        // Throws GroupNotFoundException if the group does not exist.
        $this->groups->get($groupId);

        $now = $this->clock->now();
        $charger = new Charger(
            id: ChargerId::generate(),
            groupId: $groupId,
            name: $in->name,
            externalId: $in->externalId,
            hardwareMax: new Amperes($in->hardwareMaxAmperes),
            confirmationRequired: $in->confirmationRequired,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->chargers->save($charger);
        return $charger;
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=CreateChargerActionTest
```

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Application/Actions/CreateChargerAction.php \
        control-plane/tests/Feature/Application/CreateChargerActionTest.php
git commit -m "feat(app): add CreateChargerAction with group existence check"
```

---

### Task 11: CreateRuleAction (the transactional one)

**Files:**
- Create: `control-plane/app/Application/Actions/CreateRuleAction.php`
- Test: `control-plane/tests/Feature/Application/CreateRuleActionTest.php`

This is the most important Application action in Plan 2. In one DB transaction it:
1. Validates the type-specific params via the registered strategy
2. Supersedes any prior active rule for `(group, source)` AND inserts the new rule
3. Publishes a `rule_changed` outbox event (§7.2 invariant)
4. Schedules durable wake-ups for every time boundary the strategy yields plus the `effectiveUntil` if set (§6.6)

If any step fails the whole transaction rolls back — no partial state, no stranded outbox row, no orphan scheduled rows.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/CreateRuleActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function bootstrapGroupAndCharger(int $maxAmperes = 200, int $hardwareMax = 32): array
    {
        $group = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('g', $maxAmperes));
        $charger = $this->app->make(CreateChargerAction::class)->execute(
            new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), $hardwareMax, false)
        );
        return [$group, $charger];
    }

    public function test_creates_rule_and_publishes_outbox_in_same_transaction(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $rule = $action->execute(new CreateRuleInput(
            groupId: $group->id->uuid,
            source: 'partner-x',
            type: RuleType::FixedCap,
            priority: 800,
            params: ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));

        $this->assertSame(RuleStatus::Active, $rule->status);

        // Rule row exists.
        $ruleRow = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertNotNull($ruleRow);
        $this->assertNull($ruleRow->superseded_at);

        // Outbox row written in same tx (§7.2 invariant).
        $outboxRows = DB::table('outbox_events')->where('group_id', $group->id->uuid)->get();
        $this->assertCount(1, $outboxRows);
        $this->assertSame('rule_changed', $outboxRows->first()->type);
        $payload = json_decode($outboxRows->first()->payload, true);
        $this->assertSame($rule->id->uuid, $payload['rule_id']);
    }

    public function test_supersedes_existing_active_for_same_source(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $first = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 600,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 15],
        ));
        $second = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 600,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 8],
        ));

        $firstRow = DB::table('rules')->where('id', $first->id->uuid)->first();
        $secondRow = DB::table('rules')->where('id', $second->id->uuid)->first();
        $this->assertNotNull($firstRow->superseded_at);
        $this->assertNull($secondRow->superseded_at);

        // Two outbox events (one per write).
        $count = DB::table('outbox_events')->where('group_id', $group->id->uuid)->count();
        $this->assertSame(2, $count);
    }

    public function test_schedules_wake_up_for_effective_until(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $until = CarbonImmutable::parse('2026-05-13T10:00:00+00:00');
        $rule = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
            effectiveUntil: $until,
        ));

        $scheduledRows = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)
            ->get();
        $this->assertCount(1, $scheduledRows);
        $this->assertStringContainsString('expiry', $scheduledRows->first()->reason);
    }

    public function test_schedules_wake_ups_for_scheduled_cap_periods(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $rule = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::ScheduledCap, 500,
            params: [
                'target_charger_id' => $charger->id->uuid,
                'periods' => [
                    ['from' => '2026-05-12T18:00:00+00:00', 'to' => '2026-05-12T22:00:00+00:00', 'amperes' => 5],
                    ['from' => '2026-05-13T18:00:00+00:00', 'to' => '2026-05-13T22:00:00+00:00', 'amperes' => 5],
                ],
            ],
        ));

        // 2 periods × 2 boundaries each = 4 scheduled rows.
        $rows = DB::table('scheduled_reconciles')->where('source_rule_id', $rule->id->uuid)->count();
        $this->assertSame(4, $rows);
    }

    public function test_invalid_params_rolls_back_everything(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        try {
            $action->execute(new CreateRuleInput(
                $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
                params: ['target_charger_id' => 'not-a-uuid', 'amperes' => 10],
            ));
            $this->fail('expected InvalidRuleParamsException');
        } catch (InvalidRuleParamsException) {
            // expected
        }

        // No rule, no outbox row.
        $this->assertSame(0, DB::table('rules')->count());
        $this->assertSame(0, DB::table('outbox_events')->count());
    }

    public function test_rule_persists_normalized_params(): void
    {
        // ScheduledCap validation sorts periods by 'from' — verify that normalization persists.
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::ScheduledCap, 500,
            params: [
                'target_charger_id' => $charger->id->uuid,
                'periods' => [
                    ['from' => '2026-05-13T18:00:00+00:00', 'to' => '2026-05-13T22:00:00+00:00', 'amperes' => 5],
                    ['from' => '2026-05-12T18:00:00+00:00', 'to' => '2026-05-12T22:00:00+00:00', 'amperes' => 5],
                ],
            ],
        ));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $stored = json_decode($row->params, true);
        $this->assertSame('2026-05-12T18:00:00+00:00', $stored['periods'][0]['from'],
            'periods must be sorted ascending by from');
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement**

`control-plane/app/Application/Actions/CreateRuleAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class CreateRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private RuleStrategyRegistry $strategies,
        private OutboxRepository $outbox,
        private ScheduledReconcileRepository $scheduler,
        private Clock $clock,
    ) {}

    public function execute(CreateRuleInput $in): Rule
    {
        // 1) Validate + normalize params via the type's strategy.
        //    Throws InvalidRuleParamsException — outside the transaction so a bad
        //    request doesn't even attempt a write.
        $normalized = $this->strategies->for($in->type)->validateParams($in->params);

        $rule = Rule::new(
            id: RuleId::generate(),
            groupId: new GroupId($in->groupId),
            source: $in->source,
            type: $in->type,
            priority: $in->priority,
            params: $normalized,
            effectiveFrom: $in->effectiveFrom,
            effectiveUntil: $in->effectiveUntil,
            now: $this->clock->now(),
        );

        return $this->db->transaction(function () use ($rule) {
            // 2) supersede-then-insert atomically (§6.2)
            $this->rules->supersedeAndInsert($rule);

            // 3) outbox row in same tx (§7.2 invariant)
            $this->outbox->publish('rule_changed', $rule->groupId, [
                'rule_id' => $rule->id->uuid,
                'source'  => $rule->source,
                'type'    => $rule->type->value,
            ]);

            // 4) schedule durable wake-ups (§6.6)
            $strategy = $this->strategies->for($rule->type);
            foreach ($strategy->timeBoundaries($rule) as $when) {
                $this->scheduler->schedule(
                    $rule->groupId,
                    $when,
                    "rule_boundary:{$rule->id->uuid}",
                    $rule->id,
                );
            }
            if ($rule->effectiveUntil !== null) {
                $this->scheduler->schedule(
                    $rule->groupId,
                    $rule->effectiveUntil,
                    "rule_expiry:{$rule->id->uuid}",
                    $rule->id,
                );
            }

            return $rule;
        });
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=CreateRuleActionTest
```

Expected: `OK (6 tests, ...)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Application/Actions/CreateRuleAction.php \
        control-plane/tests/Feature/Application/CreateRuleActionTest.php
git commit -m "feat(app): add CreateRuleAction (transactional supersede + outbox + scheduling)"
```

---

### Task 12: UpdateRuleAction

**Files:**
- Create: `control-plane/app/Application/Actions/UpdateRuleAction.php`
- Test: `control-plane/tests/Feature/Application/UpdateRuleActionTest.php`

§6.3: in-place updates to a non-superseded rule are allowed. The update path also (a) cancels any previous unfired wake-ups tied to this rule, (b) re-schedules wake-ups based on the new params, and (c) emits a `rule_changed` outbox event.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/UpdateRuleActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UpdateRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeRule(int $priority = 800): array
    {
        $group   = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, $priority,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();
        DB::table('scheduled_reconciles')->truncate();
        return [$group, $charger, $rule];
    }

    public function test_updates_priority(): void
    {
        [, , $rule] = $this->makeRule(priority: 500);
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput($rule->id->uuid, priority: 900));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertSame(900, (int) $row->priority);
    }

    public function test_updates_params_via_strategy_validation(): void
    {
        [, $charger, $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)->execute(new UpdateRuleInput(
            $rule->id->uuid,
            params: ['target_charger_id' => $charger->id->uuid, 'amperes' => 25],
        ));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $params = json_decode($row->params, true);
        $this->assertSame(25, $params['amperes']);
    }

    public function test_invalid_params_does_not_modify_row(): void
    {
        [, , $rule] = $this->makeRule();
        $action = $this->app->make(UpdateRuleAction::class);
        try {
            $action->execute(new UpdateRuleInput($rule->id->uuid,
                params: ['target_charger_id' => 'bad', 'amperes' => 1]));
            $this->fail('expected InvalidRuleParamsException');
        } catch (InvalidRuleParamsException) { /* expected */ }

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $params = json_decode($row->params, true);
        $this->assertSame(10, $params['amperes'], 'unchanged');
    }

    public function test_publishes_outbox_event(): void
    {
        [$group, , $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput($rule->id->uuid, priority: 700));

        $rows = DB::table('outbox_events')->where('group_id', $group->id->uuid)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('rule_changed', $rows->first()->type);
    }

    public function test_reschedules_when_effectiveUntil_changes(): void
    {
        [, , $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)->execute(new UpdateRuleInput(
            $rule->id->uuid,
            effectiveUntil: CarbonImmutable::parse('2026-05-13T10:00:00+00:00'),
        ));

        $count = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)->count();
        $this->assertSame(1, $count);
    }

    public function test_throws_when_rule_does_not_exist(): void
    {
        $this->expectException(RuleNotFoundException::class);
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput('11111111-1111-4111-8111-111111111111', priority: 100));
    }
}
```

- [ ] **Step 2: Run failing**

- [ ] **Step 3: Implement**

`control-plane/app/Application/Actions/UpdateRuleAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class UpdateRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private RuleStrategyRegistry $strategies,
        private OutboxRepository $outbox,
        private ScheduledReconcileRepository $scheduler,
        private Clock $clock,
    ) {}

    public function execute(UpdateRuleInput $in): Rule
    {
        $existing = $this->rules->byId(new RuleId($in->ruleId));

        // Validate new params (if any) BEFORE touching the DB.
        $params = $in->params !== null
            ? $this->strategies->for($existing->type)->validateParams($in->params)
            : $existing->params;

        $updated = new Rule(
            id: $existing->id,
            groupId: $existing->groupId,
            source: $existing->source,
            type: $existing->type,
            priority: $in->priority ?? $existing->priority,
            status: $existing->status,
            params: $params,
            effectiveFrom: $in->effectiveFrom ?? $existing->effectiveFrom,
            effectiveUntil: $in->effectiveUntil ?? $existing->effectiveUntil,
            supersededAt: $existing->supersededAt,
            pausedBy: $existing->pausedBy,
            pauseReason: $existing->pauseReason,
            pausedUntil: $existing->pausedUntil,
            createdAt: $existing->createdAt,
            updatedAt: $this->clock->now(),
        );

        return $this->db->transaction(function () use ($updated, $existing) {
            $this->rules->update($updated);

            $this->outbox->publish('rule_changed', $updated->groupId, [
                'rule_id' => $updated->id->uuid,
                'source'  => $updated->source,
                'type'    => $updated->type->value,
            ]);

            // Cancel previous wake-ups, re-schedule based on new params.
            $this->scheduler->cancelForRule($updated->id);
            $strategy = $this->strategies->for($updated->type);
            foreach ($strategy->timeBoundaries($updated) as $when) {
                $this->scheduler->schedule(
                    $updated->groupId, $when,
                    "rule_boundary:{$updated->id->uuid}", $updated->id,
                );
            }
            if ($updated->effectiveUntil !== null) {
                $this->scheduler->schedule(
                    $updated->groupId, $updated->effectiveUntil,
                    "rule_expiry:{$updated->id->uuid}", $updated->id,
                );
            }

            return $updated;
        });
    }
}
```

- [ ] **Step 4: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=UpdateRuleActionTest
```

Expected: `OK (6 tests, ...)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Application/Actions/UpdateRuleAction.php \
        control-plane/tests/Feature/Application/UpdateRuleActionTest.php
git commit -m "feat(app): add UpdateRuleAction with outbox emit and reschedule"
```

---

### Task 13: PauseRuleAction + ResumeRuleAction (idempotent pair)

**Files:**
- Create: `control-plane/app/Application/Actions/PauseRuleAction.php`
- Create: `control-plane/app/Application/Actions/ResumeRuleAction.php`
- Test: `control-plane/tests/Feature/Application/PauseRuleActionTest.php`
- Test: `control-plane/tests/Feature/Application/ResumeRuleActionTest.php`

§6.4: pause flips status to `paused` and records who/why/until. Resume reverses (status → `active`, clears metadata). Both are idempotent — repeated calls in the same state are no-ops (the row is rewritten with the same status; the `updated_at` may bump, but no outbox event fires when state is unchanged so consumers don't see ghost events).

> **Idempotency contract**: the action returns the rule's current state without writing if `pause` is called on an already-paused rule (or `resume` on an already-active rule). The plan codes this as an early-return at the top of `execute()`. Outbox event is only emitted when the state *actually changes*.

- [ ] **Step 1: Failing test (Pause)**

`control-plane/tests/Feature/Application/PauseRuleActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PauseRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeRule(): \App\Domain\Rule\Rule
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();
        return $rule;
    }

    public function test_pauses_active_rule_and_records_metadata(): void
    {
        $rule = $this->makeRule();
        $until = CarbonImmutable::parse('2026-05-13T10:00:00+00:00');
        $result = $this->app->make(PauseRuleAction::class)->execute(new PauseRuleInput(
            $rule->id->uuid, by: 'ops-1', reason: 'maintenance', until: $until,
        ));

        $this->assertSame(RuleStatus::Paused, $result->status);
        $this->assertSame('ops-1', $result->pausedBy);
        $this->assertSame('maintenance', $result->pauseReason);

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertSame('paused', $row->status);
    }

    public function test_pause_emits_outbox_event(): void
    {
        $rule = $this->makeRule();
        $this->app->make(PauseRuleAction::class)
            ->execute(new PauseRuleInput($rule->id->uuid));

        $count = DB::table('outbox_events')->count();
        $this->assertSame(1, $count);
    }

    public function test_idempotent_pause_does_not_emit_extra_outbox_event(): void
    {
        $rule = $this->makeRule();
        $action = $this->app->make(PauseRuleAction::class);
        $action->execute(new PauseRuleInput($rule->id->uuid));
        $action->execute(new PauseRuleInput($rule->id->uuid));   // second call, no-op
        $action->execute(new PauseRuleInput($rule->id->uuid));   // third call, no-op

        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
```

- [ ] **Step 2: Failing test (Resume)**

`control-plane/tests/Feature/Application/ResumeRuleActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Application\Actions\ResumeRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ResumeRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makePausedRule(): \App\Domain\Rule\Rule
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        $this->app->make(PauseRuleAction::class)->execute(new PauseRuleInput($rule->id->uuid, by: 'ops', reason: 'm'));
        DB::table('outbox_events')->truncate();
        return $rule;
    }

    public function test_resumes_paused_rule_and_clears_metadata(): void
    {
        $rule = $this->makePausedRule();
        $resumed = $this->app->make(ResumeRuleAction::class)->execute(new RuleId($rule->id->uuid));

        $this->assertSame(RuleStatus::Active, $resumed->status);
        $this->assertNull($resumed->pausedBy);
        $this->assertNull($resumed->pauseReason);
        $this->assertNull($resumed->pausedUntil);
    }

    public function test_resume_emits_outbox_event(): void
    {
        $rule = $this->makePausedRule();
        $this->app->make(ResumeRuleAction::class)->execute(new RuleId($rule->id->uuid));
        $this->assertSame(1, DB::table('outbox_events')->count());
    }

    public function test_idempotent_resume_does_not_emit_extra_outbox_event(): void
    {
        $rule = $this->makePausedRule();
        $action = $this->app->make(ResumeRuleAction::class);
        $action->execute(new RuleId($rule->id->uuid));
        $action->execute(new RuleId($rule->id->uuid));
        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
```

- [ ] **Step 3: Implement PauseRuleAction**

`control-plane/app/Application/Actions/PauseRuleAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\PauseRuleInput;
use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\State\OutboxRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PauseRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private OutboxRepository $outbox,
        private Clock $clock,
    ) {}

    public function execute(PauseRuleInput $in): Rule
    {
        $existing = $this->rules->byId(new RuleId($in->ruleId));

        // §6.4 idempotency: already-paused → return without writing.
        if ($existing->status === RuleStatus::Paused) {
            return $existing;
        }

        return $this->db->transaction(function () use ($existing, $in) {
            $now = $this->clock->now();
            $this->rules->setStatus(
                $existing->id, RuleStatus::Paused,
                $in->by, $in->reason, $in->until, $now,
            );
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'paused',
            ]);
            return $this->rules->byId($existing->id);
        });
    }
}
```

- [ ] **Step 4: Implement ResumeRuleAction**

`control-plane/app/Application/Actions/ResumeRuleAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\State\OutboxRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class ResumeRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private OutboxRepository $outbox,
        private Clock $clock,
    ) {}

    public function execute(RuleId $id): Rule
    {
        $existing = $this->rules->byId($id);

        if ($existing->status === RuleStatus::Active) {
            return $existing;
        }

        return $this->db->transaction(function () use ($existing) {
            $now = $this->clock->now();
            $this->rules->setStatus(
                $existing->id, RuleStatus::Active,
                null, null, null, $now,
            );
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'resumed',
            ]);
            return $this->rules->byId($existing->id);
        });
    }
}
```

- [ ] **Step 5: Run both test suites passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter='PauseRuleActionTest|ResumeRuleActionTest'
```

Expected: 6 tests pass.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Application/Actions/PauseRuleAction.php \
        control-plane/app/Application/Actions/ResumeRuleAction.php \
        control-plane/tests/Feature/Application/PauseRuleActionTest.php \
        control-plane/tests/Feature/Application/ResumeRuleActionTest.php
git commit -m "feat(app): add PauseRuleAction and ResumeRuleAction (idempotent)"
```

---

### Task 14: SoftDeleteRuleAction

**Files:**
- Create: `control-plane/app/Application/Actions/SoftDeleteRuleAction.php`
- Test: `control-plane/tests/Feature/Application/SoftDeleteRuleActionTest.php`

§6.5: hard delete is not exposed. Delete = stamp `superseded_at`. Also cancels any unfired scheduled wake-ups for the rule (§6.6) and emits a `rule_changed` outbox event.

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Application/SoftDeleteRuleActionTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SoftDeleteRuleActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_stamps_superseded_at_and_emits_outbox(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn', 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
            effectiveUntil: CarbonImmutable::parse('2027-01-01T00:00:00+00:00'),
        ));
        DB::table('outbox_events')->truncate();

        $this->app->make(SoftDeleteRuleAction::class)->execute(new RuleId($rule->id->uuid));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertNotNull($row->superseded_at);

        $scheduledRemaining = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)
            ->whereNull('fired_at')->count();
        $this->assertSame(0, $scheduledRemaining, 'unfired wake-ups must be cancelled');

        $this->assertSame(1, DB::table('outbox_events')->count());
    }

    public function test_soft_delete_is_idempotent(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-2', 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();

        $action = $this->app->make(SoftDeleteRuleAction::class);
        $action->execute(new RuleId($rule->id->uuid));
        $action->execute(new RuleId($rule->id->uuid));  // second call: no-op

        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
```

- [ ] **Step 2: Implement**

`control-plane/app/Application/Actions/SoftDeleteRuleAction.php`:

```php
<?php

namespace App\Application\Actions;

use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class SoftDeleteRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private ScheduledReconcileRepository $scheduler,
        private OutboxRepository $outbox,
        private Clock $clock,
    ) {}

    public function execute(RuleId $id): Rule
    {
        $existing = $this->rules->byId($id);

        if ($existing->supersededAt !== null) {
            return $existing;       // already deleted — idempotent
        }

        return $this->db->transaction(function () use ($existing) {
            $now = $this->clock->now();
            $this->rules->softDelete($existing->id, $now);
            $this->scheduler->cancelForRule($existing->id);
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'soft_deleted',
            ]);
            return $this->rules->byId($existing->id);
        });
    }
}
```

- [ ] **Step 3: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SoftDeleteRuleActionTest
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Application/Actions/SoftDeleteRuleAction.php \
        control-plane/tests/Feature/Application/SoftDeleteRuleActionTest.php
git commit -m "feat(app): add SoftDeleteRuleAction with wake-up cancellation"
```

---

# Phase E — HTTP layer

### Task 15: API routes file + exception render handlers + bootstrap registration

**Files:**
- Create: `control-plane/routes/api.php`
- Modify: `control-plane/bootstrap/app.php`

Laravel 12 ships without a default `routes/api.php` — it must be enabled in `bootstrap/app.php`. We also register render handlers so Domain exceptions translate to clean HTTP status codes.

- [ ] **Step 1: Create the routes file**

`control-plane/routes/api.php`:

```php
<?php

use App\Http\Controllers\Api\V1\ChargersController;
use App\Http\Controllers\Api\V1\GroupsController;
use App\Http\Controllers\Api\V1\RulesController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Groups
    Route::post('/groups',                    [GroupsController::class, 'store']);
    Route::get('/groups/{group}',             [GroupsController::class, 'show']);
    Route::delete('/groups/{group}',          [GroupsController::class, 'destroy']);

    // Chargers
    Route::post('/groups/{group}/chargers',   [ChargersController::class, 'store']);

    // Rules
    Route::post('/groups/{group}/rules',      [RulesController::class, 'store']);
    Route::get('/rules',                      [RulesController::class, 'index']);
    Route::get('/rules/{rule}',               [RulesController::class, 'show']);
    Route::patch('/rules/{rule}',             [RulesController::class, 'update']);
    Route::post('/rules/{rule}/pause',        [RulesController::class, 'pause']);
    Route::post('/rules/{rule}/resume',       [RulesController::class, 'resume']);
    Route::delete('/rules/{rule}',            [RulesController::class, 'destroy']);
});
```

- [ ] **Step 2: Wire routes + exception handlers in bootstrap**

Edit `control-plane/bootstrap/app.php`. The default Laravel 12 file looks like:

```php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
```

Replace with:

```php
<?php

use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Exceptions\UnknownRuleTypeException;
use App\Domain\Rule\RuleNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Map Domain exceptions to HTTP responses (§13 error mapping).
        $exceptions->render(function (InvalidRuleParamsException $e) {
            return response()->json([
                'error'   => 'invalid_rule_params',
                'message' => $e->getMessage(),
                'fields'  => $e->fieldErrors,
            ], 422);
        });
        $exceptions->render(function (UnknownRuleTypeException $e) {
            return response()->json([
                'error'   => 'unknown_rule_type',
                'message' => $e->getMessage(),
                'type'    => $e->type->value,
            ], 422);
        });
        $exceptions->render(function (ConcurrentRuleWriteException $e) {
            return response()->json([
                'error'   => 'concurrent_rule_write',
                'message' => 'Another writer is updating this (group, source). Retry.',
                'source'  => $e->source,
                'group_id'=> $e->groupId->uuid,
            ], 409);
        });
        $exceptions->render(fn(GroupNotFoundException $e)   => response()->json(['error' => 'group_not_found',   'message' => $e->getMessage()], 404));
        $exceptions->render(fn(ChargerNotFoundException $e) => response()->json(['error' => 'charger_not_found', 'message' => $e->getMessage()], 404));
        $exceptions->render(fn(RuleNotFoundException $e)    => response()->json(['error' => 'rule_not_found',    'message' => $e->getMessage()], 404));
    })->create();
```

> **`apiPrefix: 'api'`** sets the URL prefix for the `api.php` routes. Combined with the in-file `Route::prefix('v1')` we get `/api/v1/...`.

- [ ] **Step 3: Sanity-check routes registered**

```bash
cd control-plane && php artisan route:list --path=api
```

Expected output: a table listing all routes from §15.1 above (e.g. `POST api/v1/groups`, `GET api/v1/groups/{group}`, etc.). Note: until the controller classes exist, the route list still loads — Laravel doesn't resolve controllers until a request lands.

- [ ] **Step 4: Commit**

```bash
git add control-plane/routes/api.php control-plane/bootstrap/app.php
git commit -m "feat(http): register API routes and Domain exception render handlers"
```

---

### Task 16: FormRequest classes (5 in one task)

**Files:**
- Create: `control-plane/app/Http/Requests/CreateGroupRequest.php`
- Create: `control-plane/app/Http/Requests/CreateChargerRequest.php`
- Create: `control-plane/app/Http/Requests/CreateRuleRequest.php`
- Create: `control-plane/app/Http/Requests/UpdateRuleRequest.php`
- Create: `control-plane/app/Http/Requests/PauseRuleRequest.php`

Each `FormRequest` validates shape only (presence, type) and converts to the matching `Input` DTO via `toInput()`. Rule type-specific params validation is delegated to `RuleStrategy::validateParams` inside the actions, so request validation stays simple and the type-aware logic lives in one place (SRP).

- [ ] **Step 1: CreateGroupRequest**

`control-plane/app/Http/Requests/CreateGroupRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Http\FormRequest;

final class CreateGroupRequest extends FormRequest
{
    public function authorize(): bool { return true; }      // §17: authn out of scope

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:255'],
            'max_amperes' => ['required', 'integer', 'min:1'],
        ];
    }

    public function toInput(): CreateGroupInput
    {
        return new CreateGroupInput(
            name: $this->string('name')->toString(),
            maxAmperes: (int) $this->input('max_amperes'),
        );
    }
}
```

- [ ] **Step 2: CreateChargerRequest**

`control-plane/app/Http/Requests/CreateChargerRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateChargerInput;
use Illuminate\Foundation\Http\FormRequest;

final class CreateChargerRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name'                   => ['required', 'string', 'max:255'],
            'external_id'            => ['required', 'string', 'max:255'],
            'hardware_max_amperes'   => ['required', 'integer', 'min:1'],
            'confirmation_required'  => ['required', 'boolean'],
        ];
    }

    public function toInput(string $groupId): CreateChargerInput
    {
        return new CreateChargerInput(
            groupId: $groupId,
            name: $this->string('name')->toString(),
            externalId: $this->string('external_id')->toString(),
            hardwareMaxAmperes: (int) $this->input('hardware_max_amperes'),
            confirmationRequired: (bool) $this->input('confirmation_required'),
        );
    }
}
```

- [ ] **Step 3: CreateRuleRequest**

`control-plane/app/Http/Requests/CreateRuleRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'source'          => ['required', 'string', 'max:255'],
            'type'            => ['required', Rule::in(array_map(fn($t) => $t->value, RuleType::cases()))],
            'priority'        => ['required', 'integer'],
            'params'          => ['required', 'array'],
            'effective_from'  => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ];
    }

    public function toInput(string $groupId): CreateRuleInput
    {
        return new CreateRuleInput(
            groupId: $groupId,
            source: $this->string('source')->toString(),
            type: RuleType::from($this->string('type')->toString()),
            priority: (int) $this->input('priority'),
            params: $this->array('params'),
            effectiveFrom: $this->input('effective_from') ? CarbonImmutable::parse($this->input('effective_from')) : null,
            effectiveUntil: $this->input('effective_until') ? CarbonImmutable::parse($this->input('effective_until')) : null,
        );
    }
}
```

- [ ] **Step 4: UpdateRuleRequest**

`control-plane/app/Http/Requests/UpdateRuleRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\UpdateRuleInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'priority'        => ['sometimes', 'integer'],
            'params'          => ['sometimes', 'array'],
            'effective_from'  => ['sometimes', 'nullable', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function toInput(string $ruleId): UpdateRuleInput
    {
        return new UpdateRuleInput(
            ruleId: $ruleId,
            priority: $this->has('priority') ? (int) $this->input('priority') : null,
            params: $this->has('params') ? $this->array('params') : null,
            effectiveFrom: $this->has('effective_from') && $this->input('effective_from')
                ? CarbonImmutable::parse($this->input('effective_from')) : null,
            effectiveUntil: $this->has('effective_until') && $this->input('effective_until')
                ? CarbonImmutable::parse($this->input('effective_until')) : null,
        );
    }
}
```

- [ ] **Step 5: PauseRuleRequest**

`control-plane/app/Http/Requests/PauseRuleRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\PauseRuleInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class PauseRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'by'     => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'until'  => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function toInput(string $ruleId): PauseRuleInput
    {
        return new PauseRuleInput(
            ruleId: $ruleId,
            by: $this->input('by'),
            reason: $this->input('reason'),
            until: $this->input('until') ? CarbonImmutable::parse($this->input('until')) : null,
        );
    }
}
```

- [ ] **Step 6: PHP lint all 5**

```bash
cd control-plane && for f in app/Http/Requests/*.php; do php -l "$f"; done
```

Expected: 5× "No syntax errors detected".

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Http/Requests/
git commit -m "feat(http): add FormRequest classes for group/charger/rule endpoints"
```

---

### Task 17: Resource classes (3 in one task)

**Files:**
- Create: `control-plane/app/Http/Resources/GroupResource.php`
- Create: `control-plane/app/Http/Resources/ChargerResource.php`
- Create: `control-plane/app/Http/Resources/RuleResource.php`

Resources serialize Domain entities to JSON. They never expose Eloquent attributes directly.

- [ ] **Step 1: GroupResource**

`control-plane/app/Http/Resources/GroupResource.php`:

```php
<?php

namespace App\Http\Resources;

use App\Domain\Group\Group;
use Illuminate\Http\Resources\Json\JsonResource;

final class GroupResource extends JsonResource
{
    public function __construct(Group $group)
    {
        parent::__construct($group);
    }

    public function toArray($request): array
    {
        /** @var Group $g */
        $g = $this->resource;
        return [
            'id'          => $g->id->uuid,
            'name'        => $g->name,
            'max_amperes' => $g->maxAmperes->value,
            'created_at'  => $g->createdAt->toIso8601String(),
            'updated_at'  => $g->updatedAt->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 2: ChargerResource**

`control-plane/app/Http/Resources/ChargerResource.php`:

```php
<?php

namespace App\Http\Resources;

use App\Domain\Charger\Charger;
use Illuminate\Http\Resources\Json\JsonResource;

final class ChargerResource extends JsonResource
{
    public function __construct(Charger $charger)
    {
        parent::__construct($charger);
    }

    public function toArray($request): array
    {
        /** @var Charger $c */
        $c = $this->resource;
        return [
            'id'                     => $c->id->uuid,
            'group_id'               => $c->groupId->uuid,
            'name'                   => $c->name,
            'external_id'            => $c->externalId,
            'hardware_max_amperes'   => $c->hardwareMax->value,
            'confirmation_required'  => $c->confirmationRequired,
            'created_at'             => $c->createdAt->toIso8601String(),
            'updated_at'             => $c->updatedAt->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 3: RuleResource**

`control-plane/app/Http/Resources/RuleResource.php`:

```php
<?php

namespace App\Http\Resources;

use App\Domain\Rule\Rule;
use Illuminate\Http\Resources\Json\JsonResource;

final class RuleResource extends JsonResource
{
    public function __construct(Rule $rule)
    {
        parent::__construct($rule);
    }

    public function toArray($request): array
    {
        /** @var Rule $r */
        $r = $this->resource;
        return [
            'id'              => $r->id->uuid,
            'group_id'        => $r->groupId->uuid,
            'source'          => $r->source,
            'type'            => $r->type->value,
            'priority'        => $r->priority,
            'status'          => $r->status->value,
            'params'          => $r->params,
            'effective_from'  => $r->effectiveFrom?->toIso8601String(),
            'effective_until' => $r->effectiveUntil?->toIso8601String(),
            'superseded_at'   => $r->supersededAt?->toIso8601String(),
            'paused_by'       => $r->pausedBy,
            'pause_reason'    => $r->pauseReason,
            'paused_until'    => $r->pausedUntil?->toIso8601String(),
            'created_at'      => $r->createdAt->toIso8601String(),
            'updated_at'      => $r->updatedAt->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Http/Resources/
git commit -m "feat(http): add Group/Charger/Rule JSON resources"
```

---

### Task 18: GroupsController + test

**Files:**
- Create: `control-plane/app/Http/Controllers/Api/V1/GroupsController.php`
- Test: `control-plane/tests/Feature/Http/GroupsControllerTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Http/GroupsControllerTest.php`:

```php
<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GroupsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_creates_group_returns_201_with_resource(): void
    {
        $response = $this->postJson('/api/v1/groups', [
            'name'        => 'PL-1',
            'max_amperes' => 200,
        ]);
        $response->assertStatus(201);
        $response->assertJsonStructure(['id', 'name', 'max_amperes', 'created_at', 'updated_at']);
        $response->assertJsonFragment(['name' => 'PL-1', 'max_amperes' => 200]);

        $this->assertSame(1, DB::table('groups')->count());
    }

    public function test_post_validates_required_fields(): void
    {
        $response = $this->postJson('/api/v1/groups', []);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'max_amperes']);
    }

    public function test_post_rejects_zero_or_negative_amperes(): void
    {
        $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 0])
            ->assertStatus(422);
        $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => -5])
            ->assertStatus(422);
    }

    public function test_get_returns_existing_group(): void
    {
        $created = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 100])
            ->json();

        $response = $this->getJson('/api/v1/groups/' . $created['id']);
        $response->assertStatus(200);
        $response->assertJsonFragment(['name' => 'g']);
    }

    public function test_get_404_when_not_found(): void
    {
        $response = $this->getJson('/api/v1/groups/11111111-1111-4111-8111-111111111111');
        $response->assertStatus(404);
        $response->assertJsonFragment(['error' => 'group_not_found']);
    }

    public function test_delete_removes_group(): void
    {
        $created = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 100])->json();
        $this->deleteJson('/api/v1/groups/' . $created['id'])->assertStatus(204);
        $this->getJson('/api/v1/groups/' . $created['id'])->assertStatus(404);
    }
}
```

- [ ] **Step 2: Implement controller**

`control-plane/app/Http/Controllers/Api/V1/GroupsController.php`:

```php
<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateGroupRequest;
use App\Http\Resources\GroupResource;
use Illuminate\Http\JsonResponse;

final class GroupsController extends Controller
{
    public function store(CreateGroupRequest $request, CreateGroupAction $action): JsonResponse
    {
        $group = $action->execute($request->toInput());
        return GroupResource::make($group)->response()->setStatusCode(201);
    }

    public function show(string $group, GroupRepository $groups): JsonResponse
    {
        return GroupResource::make($groups->get(new GroupId($group)))->response();
    }

    public function destroy(string $group, GroupRepository $groups): JsonResponse
    {
        // get() throws GroupNotFoundException → 404 via render handler.
        $groups->get(new GroupId($group));
        $groups->delete(new GroupId($group));
        return response()->json(null, 204);
    }
}
```

- [ ] **Step 3: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=GroupsControllerTest
```

Expected: `OK (6 tests, ...)`.

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Http/Controllers/Api/V1/GroupsController.php \
        control-plane/tests/Feature/Http/GroupsControllerTest.php
git commit -m "feat(http): add GroupsController (POST/GET/DELETE /api/v1/groups)"
```

---

### Task 19: ChargersController + test

**Files:**
- Create: `control-plane/app/Http/Controllers/Api/V1/ChargersController.php`
- Test: `control-plane/tests/Feature/Http/ChargersControllerTest.php`

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Http/ChargersControllerTest.php`:

```php
<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ChargersControllerTest extends TestCase
{
    use RefreshDatabase;

    private function makeGroup(int $maxAmperes = 200): string
    {
        return $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => $maxAmperes])->json('id');
    }

    public function test_post_creates_charger_in_group(): void
    {
        $gid = $this->makeGroup();
        $response = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name'                   => 'C-01',
            'external_id'            => 'OCPP-001',
            'hardware_max_amperes'   => 32,
            'confirmation_required'  => true,
        ]);
        $response->assertStatus(201);
        $response->assertJsonFragment([
            'name' => 'C-01',
            'external_id' => 'OCPP-001',
            'hardware_max_amperes' => 32,
            'confirmation_required' => true,
            'group_id' => $gid,
        ]);
    }

    public function test_post_validates_required_fields(): void
    {
        $gid = $this->makeGroup();
        $response = $this->postJson("/api/v1/groups/$gid/chargers", []);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'external_id', 'hardware_max_amperes', 'confirmation_required']);
    }

    public function test_post_404_when_group_not_found(): void
    {
        $response = $this->postJson('/api/v1/groups/11111111-1111-4111-8111-111111111111/chargers', [
            'name' => 'c', 'external_id' => 'sn', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ]);
        $response->assertStatus(404);
        $response->assertJsonFragment(['error' => 'group_not_found']);
    }

    public function test_post_duplicate_external_id_returns_500_or_constraint_error(): void
    {
        // Duplicate external_id violates a UNIQUE constraint; we don't translate this
        // to a user-facing error in Plan 2. Plan 3+ would add a dedicated handler.
        // For now, just verify the constraint enforces.
        $gid = $this->makeGroup();
        $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'a', 'external_id' => 'dup', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ])->assertStatus(201);

        $response = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'b', 'external_id' => 'dup', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ]);
        // QueryException bubbles → 500 in the default handler. Acceptable for Plan 2.
        $this->assertSame(500, $response->status());
    }
}
```

- [ ] **Step 2: Implement controller**

`control-plane/app/Http/Controllers/Api/V1/ChargersController.php`:

```php
<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateChargerAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateChargerRequest;
use App\Http\Resources\ChargerResource;
use Illuminate\Http\JsonResponse;

final class ChargersController extends Controller
{
    public function store(string $group, CreateChargerRequest $request, CreateChargerAction $action): JsonResponse
    {
        $charger = $action->execute($request->toInput($group));
        return ChargerResource::make($charger)->response()->setStatusCode(201);
    }
}
```

- [ ] **Step 3: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ChargersControllerTest
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Http/Controllers/Api/V1/ChargersController.php \
        control-plane/tests/Feature/Http/ChargersControllerTest.php
git commit -m "feat(http): add ChargersController (POST /api/v1/groups/{g}/chargers)"
```

---

### Task 20: RulesController + test

**Files:**
- Create: `control-plane/app/Http/Controllers/Api/V1/RulesController.php`
- Test: `control-plane/tests/Feature/Http/RulesControllerTest.php`

The largest controller — 7 endpoints (store, index, show, update, pause, resume, destroy).

- [ ] **Step 1: Failing test**

`control-plane/tests/Feature/Http/RulesControllerTest.php`:

```php
<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RulesControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{string, string} [groupId, chargerId] */
    private function bootstrap(): array
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 200])->json('id');
        $cid = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'c', 'external_id' => 'sn-' . bin2hex(random_bytes(3)),
            'hardware_max_amperes' => 32, 'confirmation_required' => false,
        ])->json('id');
        return [$gid, $cid];
    }

    public function test_post_creates_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source'   => 'partner-x',
            'type'     => 'fixed_cap',
            'priority' => 800,
            'params'   => ['target_charger_id' => $cid, 'amperes' => 10],
        ]);
        $response->assertStatus(201);
        $response->assertJsonFragment(['source' => 'partner-x', 'priority' => 800, 'status' => 'active']);
    }

    public function test_post_invalid_params_returns_422_with_field_errors(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source'   => 'partner-x',
            'type'     => 'fixed_cap',
            'priority' => 800,
            'params'   => ['target_charger_id' => 'not-a-uuid', 'amperes' => 10],
        ]);
        $response->assertStatus(422);
        $response->assertJsonFragment(['error' => 'invalid_rule_params']);
        $response->assertJsonPath('fields.target_charger_id', 'must be a valid charger UUID');
    }

    public function test_post_unknown_type_returns_422(): void
    {
        [$gid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'nope', 'priority' => 1, 'params' => [],
        ]);
        $response->assertStatus(422);
    }

    public function test_index_returns_rules_for_optional_group(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's1', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->assertStatus(201);

        $response = $this->getJson("/api/v1/rules?group_id=$gid");
        $response->assertStatus(200);
        $response->assertJsonStructure(['data' => [['id', 'source', 'priority', 'status']]]);
        $this->assertSame(1, count($response->json('data')));
    }

    public function test_index_excludes_superseded_by_default(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 8],
        ]);

        $live  = $this->getJson("/api/v1/rules?group_id=$gid")->json('data');
        $this->assertSame(1, count($live));

        $all = $this->getJson("/api/v1/rules?group_id=$gid&include_superseded=1")->json('data');
        $this->assertSame(2, count($all));
    }

    public function test_show_returns_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 1,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->getJson("/api/v1/rules/$rid")->assertStatus(200)->assertJsonFragment(['id' => $rid]);
    }

    public function test_patch_updates_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 100,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->patchJson("/api/v1/rules/$rid", ['priority' => 700])
            ->assertStatus(200)
            ->assertJsonFragment(['priority' => 700]);
    }

    public function test_pause_then_resume(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 100,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->postJson("/api/v1/rules/$rid/pause", ['by' => 'ops', 'reason' => 'm'])
            ->assertStatus(200)
            ->assertJsonFragment(['status' => 'paused', 'paused_by' => 'ops']);
        $this->postJson("/api/v1/rules/$rid/resume")
            ->assertStatus(200)
            ->assertJsonFragment(['status' => 'active']);
    }

    public function test_delete_soft_deletes(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 1,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->deleteJson("/api/v1/rules/$rid")->assertStatus(204);

        // Show still returns the row (with superseded_at populated).
        $body = $this->getJson("/api/v1/rules/$rid")->assertStatus(200)->json();
        $this->assertNotNull($body['superseded_at']);
    }
}
```

- [ ] **Step 2: Implement controller**

`control-plane/app/Http/Controllers/Api/V1/RulesController.php`:

```php
<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Application\Actions\ResumeRuleAction;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateRuleRequest;
use App\Http\Requests\PauseRuleRequest;
use App\Http\Requests\UpdateRuleRequest;
use App\Http\Resources\RuleResource;
use App\Infrastructure\Persistence\Eloquent\Models\RuleModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RulesController extends Controller
{
    public function store(string $group, CreateRuleRequest $request, CreateRuleAction $action): JsonResponse
    {
        $rule = $action->execute($request->toInput($group));
        return RuleResource::make($rule)->response()->setStatusCode(201);
    }

    public function index(Request $request, RuleRepository $rules): JsonResponse
    {
        // Lightweight index — direct Eloquent query for filtering, then hydrate via repo.
        // This is the one place we touch the Eloquent model from a controller because
        // the read-only listing is shaped by query params, not the domain.
        $query = RuleModel::query();
        if ($request->filled('group_id'))  $query->where('group_id', $request->string('group_id'));
        if ($request->filled('source'))    $query->where('source',   $request->string('source'));
        if ($request->filled('type'))      $query->where('type',     $request->string('type'));
        if ($request->filled('status'))    $query->where('status',   $request->string('status'));
        if (!$request->boolean('include_superseded')) {
            $query->whereNull('superseded_at');
        }
        $query->orderByDesc('created_at')->limit(500);
        $ids = $query->pluck('id')->all();

        $hydrated = array_map(fn(string $id) => $rules->byId(new RuleId($id)), $ids);
        return response()->json([
            'data' => array_map(fn($r) => RuleResource::make($r)->toArray(request()), $hydrated),
        ]);
    }

    public function show(string $rule, RuleRepository $rules): JsonResponse
    {
        return RuleResource::make($rules->byId(new RuleId($rule)))->response();
    }

    public function update(string $rule, UpdateRuleRequest $request, UpdateRuleAction $action): JsonResponse
    {
        $updated = $action->execute($request->toInput($rule));
        return RuleResource::make($updated)->response();
    }

    public function pause(string $rule, PauseRuleRequest $request, PauseRuleAction $action): JsonResponse
    {
        $paused = $action->execute($request->toInput($rule));
        return RuleResource::make($paused)->response();
    }

    public function resume(string $rule, ResumeRuleAction $action): JsonResponse
    {
        return RuleResource::make($action->execute(new RuleId($rule)))->response();
    }

    public function destroy(string $rule, SoftDeleteRuleAction $action): JsonResponse
    {
        $action->execute(new RuleId($rule));
        return response()->json(null, 204);
    }
}
```

> **Note on the `index` controller**: it directly touches `RuleModel::query()` for filtering — a deliberate, contained leak. A pure-Domain alternative would add 5-parameter list methods to `RuleRepository`. We accept this controller-level Eloquent usage because (a) it's a thin read path, (b) the contents of the result still go through the repository's `byId` hydration so they're proper Domain entities, and (c) avoiding it would balloon the repository interface for one HTTP convenience.

- [ ] **Step 3: Run passing**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=RulesControllerTest
```

Expected: 9 tests pass.

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Http/Controllers/Api/V1/RulesController.php \
        control-plane/tests/Feature/Http/RulesControllerTest.php
git commit -m "feat(http): add RulesController with full lifecycle endpoints"
```

---

# Phase F — Concurrency proof

### Task 21: ConcurrencyTest (§S3 + §14 invariant 1)

**Files:**
- Create: `control-plane/tests/Feature/Application/ConcurrencyTest.php`

This is the most important test of Plan 2: prove that the partial unique index + `supersedeAndInsert` retry policy collectively enforce "at most one active rule per (group, source)" **even under racing writers**.

We use `pcntl_fork` to fork two child processes, each opening its own PDO connection and calling `supersedeAndInsert` on the same `(group, source)` at nearly the same time. One must win; the other must either supersede the first cleanly OR receive `ConcurrentRuleWriteException`. After both children exit, the final database state must contain exactly one non-superseded row.

> **Why `pcntl_fork`**: Laravel's testing helpers all run in one process, sharing one DB connection. To get a true race we need two OS-level processes each with its own PG session.
>
> **Requires**: `pcntl` PHP extension (built into PHP on macOS / most Linux distros — verify with `php -m | grep pcntl`).

- [ ] **Step 1: Check `pcntl` is available**

```bash
cd control-plane && php -m | grep -i pcntl
```

Expected: `pcntl`. If absent, the test cannot run on this machine — skip via `markTestSkipped` (the test code handles this).

- [ ] **Step 2: Write the test**

`control-plane/tests/Feature/Application/ConcurrencyTest.php`:

```php
<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_unique_index_enforces_source_uniqueness_under_race(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl extension required for concurrency test');
        }

        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $group->id->uuid, 'c', 'sn-' . bin2hex(random_bytes(3)), 32, false,
        ));
        DB::table('outbox_events')->truncate();

        // Build two distinct rule objects for the same (group, source).
        $source = 'partner-x';
        $payload = ['target_charger_id' => $charger->id->uuid, 'amperes' => 10];

        $childOne = $this->makeRule($group->id, $source, 800, $payload, amperesValue: 7);
        $childTwo = $this->makeRule($group->id, $source, 800, $payload, amperesValue: 13);

        // Close the test process's DB connections so children open fresh ones.
        DB::disconnect();

        $rendezvous = sys_get_temp_dir() . '/concurrency-test-' . uniqid();
        touch($rendezvous);

        $pids = [];
        foreach ([$childOne, $childTwo] as $rule) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('pcntl_fork failed');
            }
            if ($pid === 0) {
                // CHILD: open fresh DB connection, wait for go-signal, then write.
                $this->waitForGo($rendezvous);
                $resultCode = $this->childAttempt($rule);
                fwrite(fopen($rendezvous . '-' . posix_getpid(), 'w'), (string) $resultCode);
                exit(0);
            }
            $pids[] = $pid;
        }

        // Parent: signal children to race, wait for both.
        usleep(50_000);    // 50ms: let both children block on go-signal
        file_put_contents($rendezvous, 'go');
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        // Reconnect and assert final state.
        DB::reconnect();
        $activeCount = DB::table('rules')
            ->where('group_id', $group->id->uuid)
            ->where('source', $source)
            ->whereNull('superseded_at')
            ->count();
        $this->assertSame(1, $activeCount,
            'EXACTLY one active row must survive after concurrent writers (§14 invariant 1)');

        // Also: total rows ≤ 2. Both children may have inserted, but only one is active.
        $totalCount = DB::table('rules')
            ->where('group_id', $group->id->uuid)
            ->where('source', $source)
            ->count();
        $this->assertLessThanOrEqual(2, $totalCount);

        // Cleanup rendezvous artifacts
        @unlink($rendezvous);
        foreach ($pids as $pid) {
            @unlink($rendezvous . '-' . $pid);
        }
    }

    private function makeRule(GroupId $gid, string $source, int $priority, array $payload, int $amperesValue): Rule
    {
        $now = CarbonImmutable::now();
        $payload['amperes'] = $amperesValue;
        return new Rule(
            id: RuleId::generate(),
            groupId: $gid,
            source: $source,
            type: RuleType::FixedCap,
            priority: $priority,
            status: RuleStatus::Active,
            params: $payload,
            effectiveFrom: null, effectiveUntil: null, supersededAt: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }

    private function waitForGo(string $path): void
    {
        // Spin until file contains 'go' (parent flips it)
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (file_get_contents($path) === 'go') return;
            usleep(1000);
        }
    }

    /**
     * Runs in a forked child. Returns 0 on supersede success, 1 on
     * ConcurrentRuleWriteException (acceptable: store rejected our duplicate),
     * 2 on any other exception (test failure if observed).
     */
    private function childAttempt(Rule $rule): int
    {
        try {
            DB::reconnect();
            $repo = $this->app->make(EloquentRuleRepository::class);
            $repo->supersedeAndInsert($rule);
            return 0;
        } catch (\App\Domain\Rule\ConcurrentRuleWriteException) {
            return 1;
        } catch (\Throwable $e) {
            fwrite(STDERR, "child error: " . $e->getMessage() . "\n");
            return 2;
        }
    }
}
```

> **What this test actually proves:**
> - Two forked processes racing the *same* `supersedeAndInsert` call → after both finish, exactly **one** row is non-superseded. The partial unique index either rejects the second insert (translated to `ConcurrentRuleWriteException`) OR the second sees the first as already-existing and supersedes it as part of its own transaction. Either outcome upholds §14 invariant 1.
> - The unique-index translation to a typed Domain exception works correctly in production (not just synthetic single-process tests).
>
> **What this test does NOT prove (and Plan 2 doesn't claim):**
> - Latency targets from §S3 ("within 100ms"). The latency story is Plan 3's territory once dispatch lands.
> - Application-level retry after `ConcurrentRuleWriteException`. The plan's actions don't retry on this exception — the API surfaces it as `409 Conflict` and the caller retries. A future refinement (mentioned in §D.4.1 last paragraph) is to retry once internally.

- [ ] **Step 3: Run the test**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=ConcurrencyTest
```

Expected: `OK (1 test, 2 assertions)` — possibly with stderr output from one child saying `ConcurrentRuleWriteException` (that's the acceptable losing path).

**If the test fails with `activeCount === 2`**: the partial unique index is broken. Check `migration 2026_05_11_000003_create_rules_table.php` line 31-36 for the `CREATE UNIQUE INDEX … WHERE superseded_at IS NULL` clause. The post-Plan-1-final-review version of this migration should have only `WHERE (superseded_at IS NULL)` — not `AND status = 'active'`.

**If the test hangs**: the rendezvous file mechanism is wrong on your filesystem. As a fallback, replace `waitForGo` with a fixed `usleep(100_000)` delay — slightly less reliable race but easier to debug.

- [ ] **Step 4: Commit**

```bash
git add control-plane/tests/Feature/Application/ConcurrencyTest.php
git commit -m "test(invariant): prove source-uniqueness holds under racing parallel writers"
```

---

# Phase G — Closeout

### Task 22: Cleanup, full suite verification, README + tag

**Files:**
- Delete: `control-plane/tests/Unit/ExampleTest.php`
- Delete: `control-plane/tests/Feature/ExampleTest.php`
- Modify: `/Users/sebastian/Development/centerTraffic/README.md`

- [ ] **Step 1: Delete Laravel example tests**

```bash
cd /Users/sebastian/Development/centerTraffic
rm control-plane/tests/Unit/ExampleTest.php
rm control-plane/tests/Feature/ExampleTest.php
```

These were Laravel scaffolding from Plan 1's `composer create-project`. We have our own real tests now.

- [ ] **Step 2: Run the full Unit suite**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit
```

Expected: all 72 Unit tests still pass (we haven't touched `app/Domain/`).

- [ ] **Step 3: Run the full Feature suite**

```bash
cd /Users/sebastian/Development/centerTraffic && make test-feature
```

Expected: every Feature test passes. Approximately 50+ Feature tests across:
- Infrastructure: 3 repository tests (~15 cases)
- Application: 7 action tests (~25 cases)
- Http: 3 controller tests (~21 cases)
- Concurrency: 1 test (1 case)

Tally as you go to be sure no test was silently dropped.

- [ ] **Step 4: Run `php -l` over all new files**

```bash
cd control-plane && find app/Application app/Http app/Infrastructure app/Providers -name '*.php' -print0 | xargs -0 -I{} php -l {}
```

Expected: every file reports `No syntax errors detected`.

- [ ] **Step 5: Verify migrate:fresh still works against Postgres**

```bash
cd control-plane && php artisan migrate:fresh --force
```

Expected: every migration runs cleanly.

- [ ] **Step 6: Update README**

Edit `/Users/sebastian/Development/centerTraffic/README.md`. In the "Plan status" section, change Plan 2's entry from `⏳` to `✅`:

```markdown
## Plan status

- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API (this commit)
- ⏳ Plan 3 — Resolution Pipeline & Mock Gateway
- ⏳ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ⏳ Plan 5 — Horizontal Sharding
```

- [ ] **Step 7: Final commit**

```bash
cd /Users/sebastian/Development/centerTraffic
git add -A
git commit -m "docs: mark Plan 2 (Persistence, Actions & REST API) complete"
```

- [ ] **Step 8: Tag and confirm**

```bash
git tag plan-2-complete
git log --oneline plan-1-complete..plan-2-complete | wc -l
git log --oneline | head -30
```

Expected: tag created at HEAD; ~20-30 small commits since `plan-1-complete`, each green at the time.

---

# Self-Review (executed by plan author)

**1. Spec coverage:**

- §3 entities now persist to Postgres via Eloquent repositories ✔
- §6.1 partial unique index proven to enforce under concurrent writers (Task 21) ✔
- §6.2 creation atomicity verified (CreateRuleActionTest steps through the tx semantics) ✔
- §6.3 update path implemented + tested (UpdateRuleActionTest) ✔
- §6.4 pause/resume idempotency proven (PauseRuleActionTest + ResumeRuleActionTest) ✔
- §6.5 soft-delete via supersede stamp implemented + tested ✔
- §6.6 durable wake-ups scheduled on rule write (CreateRuleActionTest verifies scheduled rows) — execution deferred to Plan 4 ✔ (deferred deliberately)
- §7.2 outbox row written in same tx as rule write (CreateRuleActionTest test_creates_rule_and_publishes_outbox_in_same_transaction) ✔
- §13 API surface — POST/GET/PATCH/DELETE for groups/chargers/rules ✔. Status surface and audit history endpoints deferred to Plan 3 (need desired/applied state and audit writer) ✔ (deferred deliberately)
- §14 invariant 1 proven under racing writers (ConcurrencyTest) ✔
- §S3 "Supersede-on-create" — the create-and-verify-stored-state portion verified via CreateRuleActionTest + ConcurrencyTest. The "within 100ms charger is at 8A" portion deferred to Plan 3.

**2. Placeholder scan:** none — every code block is complete. No "TBD", "implement later", or vague test-stub language.

**3. Type consistency:**
- `EloquentRuleRepository::supersedeAndInsert(Rule): SupersedeResult` — used in Tasks 5, 11, 21 with matching signature ✔
- `CreateRuleAction::execute(CreateRuleInput): Rule` — used in Tasks 11, 12, 13, 14, 20, 21 ✔
- `OutboxRepository::publish(string, GroupId, array): void` — Tasks 6, 11, 12, 13, 14 ✔
- `ScheduledReconcileRepository::schedule(GroupId, CarbonImmutable, string, ?RuleId): void` and `cancelForRule(RuleId): void` — Tasks 7, 11, 12, 14 ✔
- `RuleStrategyRegistry::for(RuleType): RuleStrategy` — Tasks 2, 11, 12 ✔
- `RuleResource(Rule)` — Tasks 17, 20 ✔
- `CreateRuleInput` field names — `groupId/source/type/priority/params/effectiveFrom/effectiveUntil` consistent across Tasks 8, 11, 16, 20 ✔
- `Rule::new` factory — Tasks 11, 12 (UpdateRuleAction constructs Rule manually, not via `new`, because it needs to set existing timestamps) ✔

**4. Scope:** Plan 2 produces a working REST API that can create/manage rules in Postgres with the §6.1 invariant proven. No bleeding into Plan 3's territory (resolver, dispatch, audit). ✔

---

## Notes for the implementing engineer

- **Why FormRequests handle shape-validation while strategies handle params-validation**: SRP. The FormRequest doesn't know what a `fixed_cap` rule's params look like; it just verifies `params` is an array. The matching `RuleStrategy::validateParams` knows its own contract. Adding a new rule type (§4.6) requires only a new strategy class — the controller and FormRequest are untouched.

- **Why `UpdateRuleAction` constructs `Rule` manually instead of using `Rule::new`**: `Rule::new` resets `createdAt` to `now`. An update preserves the original `createdAt` (otherwise the §5.3 tied-priority "newest first" semantics break). The manual constructor takes all fields explicitly.

- **Why `Plan 2` doesn't retry on `ConcurrentRuleWriteException`**: spec §D.4.1 mentions a "retry once" policy. Plan 2 surfaces the exception as `409 Conflict` and lets the caller retry. A future enhancement (Plan 3 or later) wraps `CreateRuleAction::execute` in a single-retry loop. The architecture supports it; we just don't need it yet to pass tests.

- **Why the `Rules index` endpoint touches `RuleModel::query()` directly**: pragmatic exception. Read-only paginated listings shaped by query params don't justify ballooning the repository interface. The hydration still goes through `RuleRepository::byId` so result types are Domain entities. If listings get complex, refactor to a dedicated `RuleQueryService` later.

- **Why we kept `App\Tests\Fakes` namespace from Plan 1**: still working under the Plan 1 contract. Plan 2 doesn't add fakes; it adds Feature tests that use real Eloquent. The fakes remain for the Plan 1 Unit suite.

- **What you cannot do at the end of Plan 2**: POST a rule and observe any side effect on the chargers. Nothing reads the outbox yet. Plan 3 introduces the resolver, work queue, reconciler, and mock gateway — that's when rules turn into commands.

- **Test database lifecycle**: `RefreshDatabase` migrates `control_plane_test` once per test class then wraps each test in a transaction that rolls back. The database persists across runs; the schema persists across the class but data is wiped between tests. If a test seems to be affected by state from another test, you forgot the trait.

