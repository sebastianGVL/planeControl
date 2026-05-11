# Plan 1 — Foundation & Domain Core Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Establish the repository skeleton, Postgres schema, and the entire pure-PHP Domain layer (value objects, 5 RuleStrategies, EligibilityFilter, Resolver, repository interfaces, Clock), proven correct by a fast Unit test suite that does not touch any infrastructure.

**Architecture:** Two-app monorepo (`control-plane/` + `mock-ocpp-gateway/`); Postgres 16 in docker-compose; Laravel 12 + PHP 8.3. Plan 1 sets up structure and Postgres migrations for every table the spec defines, but only *exercises* the pure-PHP Domain layer. The Resolver — a Chain-of-Responsibility driver over five Strategy implementations sharing a `ResolutionContext` — passes the §5.4 Worked Example as its acceptance test. No Eloquent, no HTTP, no daemons in this plan.

**Tech Stack:** Laravel 12.x, PHP 8.3+, PostgreSQL 16, PHPUnit 11, Carbon (`CarbonImmutable`), `ramsey/uuid` (UUID generation), Docker + Docker Compose.

**Spec section coverage:** §2 glossary, §3 domain model, §4 rule types, §5 conflict resolution, §6.6 time boundaries (interface only — durable wake-ups land in Plan 4). §5.4 Worked Example becomes a unit test. §14 hard invariants 4–7 are deferred to later plans; invariant 1 (source uniqueness) has its DB enforcement created here, exercised in Plan 2.

**Reference design:** [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](../specs/2026-05-11-ev-charger-control-plane-design.md). All section references below (e.g. §4.3) refer to `spec.md` unless noted as §D.x for the design doc.

---

## File map (what gets created in this plan)

**Top-level**
- Create `Makefile` — `up | down | test | test-unit | migrate | fresh`
- Create `docker-compose.yml` — Postgres 16 service (apps in later plans)
- Create `README.md` — pointers to spec & design
- Create `.gitignore`

**`control-plane/` (Laravel 12)**
- Create via `composer create-project laravel/laravel control-plane "^12.0"` then prune/rewrite per below.
- Create `composer.json` (with `App\` PSR-4 to `app/`)
- Create `phpunit.xml` (three suites)
- Create `.env.example`
- Create `config/control_plane.php`

**Migrations** (`control-plane/database/migrations/`)
- `2026_05_11_000001_create_groups_table.php`
- `2026_05_11_000002_create_chargers_table.php`
- `2026_05_11_000003_create_rules_table.php`
- `2026_05_11_000004_create_desired_states_table.php`
- `2026_05_11_000005_create_applied_states_table.php`
- `2026_05_11_000006_create_scheduled_reconciles_table.php`
- `2026_05_11_000007_create_audit_events_table.php`
- `2026_05_11_000008_create_outbox_events_table.php`
- `2026_05_11_000009_create_charger_work_queue_table.php`
- `2026_05_11_000010_create_shard_leases_table.php`

**Domain layer** (`control-plane/app/Domain/`)

*Common*
- `Common/Amperes.php` (value object — non-negative integer)
- `Common/GroupId.php`, `Common/ChargerId.php`, `Common/RuleId.php` (UUID-wrapping value objects)
- `Common/Clock.php` (interface)
- `Common/SystemClock.php` (production impl)
- `Common/Exceptions/InvalidAmperesException.php`

*Group / Charger*
- `Group/Group.php`
- `Group/GroupRepository.php` (interface)
- `Charger/Charger.php`
- `Charger/ChargerRepository.php` (interface)

*Rule*
- `Rule/RuleType.php` (backed enum)
- `Rule/RuleStatus.php` (backed enum)
- `Rule/Rule.php`
- `Rule/RuleRepository.php` (interface)
- `Rule/RuleStrategy.php` (interface — **Strategy pattern**)
- `Rule/RuleStrategyRegistry.php` (**Factory**)
- `Rule/Strategies/FixedCapStrategy.php`
- `Rule/Strategies/EvenSplitStrategy.php`
- `Rule/Strategies/ExcludeStrategy.php`
- `Rule/Strategies/ReserveStrategy.php`
- `Rule/Strategies/ScheduledCapStrategy.php`
- `Rule/Exceptions/InvalidRuleParamsException.php`
- `Rule/Exceptions/UnknownRuleTypeException.php`

*Resolver*
- `Resolver/Allocation.php` (value object — amperes + sourceRuleId)
- `Resolver/DesiredStateMap.php` (value object — chargerId → Allocation)
- `Resolver/ResolutionContext.php` (mutable per-resolve state)
- `Resolver/Resolver.php` (**Chain of Responsibility** driver)
- `Resolver/RuleSpecification.php` (interface — **Specification pattern**)
- `Resolver/Specifications/NotPaused.php`
- `Resolver/Specifications/NotSuperseded.php`
- `Resolver/Specifications/WithinEffectiveWindow.php`
- `Resolver/EligibilityFilter.php`

*State (interfaces only in this plan)*
- `State/DesiredStateRepository.php`
- `State/AppliedStateRepository.php`
- `State/OutboxRepository.php`
- `State/ScheduledReconcileRepository.php`
- `State/WorkQueueRepository.php`
- `State/AuditWriter.php`

**Tests** (`control-plane/tests/`)
- `tests/Unit/Common/AmperesTest.php`
- `tests/Unit/Common/SystemClockTest.php`
- `tests/Unit/Common/FakeClock.php` (helper, used by other tests)
- `tests/Unit/Rule/RuleStrategyRegistryTest.php`
- `tests/Unit/Rule/Strategies/FixedCapStrategyTest.php`
- `tests/Unit/Rule/Strategies/EvenSplitStrategyTest.php`
- `tests/Unit/Rule/Strategies/ExcludeStrategyTest.php`
- `tests/Unit/Rule/Strategies/ReserveStrategyTest.php`
- `tests/Unit/Rule/Strategies/ScheduledCapStrategyTest.php`
- `tests/Unit/Resolver/ResolutionContextTest.php`
- `tests/Unit/Resolver/EligibilityFilterTest.php`
- `tests/Unit/Resolver/ResolverTest.php` (contains §5.4 Worked Example)
- `tests/Unit/Fakes/InMemoryRuleRepository.php`
- `tests/Unit/Fakes/InMemoryGroupRepository.php`
- `tests/Unit/Fakes/InMemoryChargerRepository.php`

---

## How to read this plan

Each task is one self-contained unit (~5–15 min): write the failing test, run it (must fail), implement the minimum to pass, run again (must pass), commit. Code blocks in steps are **the actual code** to paste — no placeholders.

Run from `centerTraffic/` (the repo root) unless a step says otherwise. After Task 1 you'll have `control-plane/` and that's where the inner commands run from.

---

# Phase A — Repository skeleton

### Task 1: Initialize repo root tooling

**Files:**
- Create `Makefile`
- Create `docker-compose.yml`
- Create `.gitignore`
- Create `README.md`

- [ ] **Step 1: Create the `.gitignore`**

```
/.idea/
/.vscode/
/node_modules/
/vendor/
.env
.env.local
.phpunit.result.cache
/control-plane/storage/logs/*.log
/control-plane/bootstrap/cache/*.php
```

- [ ] **Step 2: Create `docker-compose.yml`**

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

volumes:
  pgdata:
```

- [ ] **Step 3: Create `Makefile`**

Note: tabs for the recipe lines, not spaces.

```makefile
.PHONY: up down logs ps fresh migrate test test-unit test-feature test-acceptance

up:
	docker compose up -d postgres
	@echo "Waiting for postgres..."
	@docker compose exec -T postgres pg_isready -U control_plane -t 30 >/dev/null
	@echo "postgres ready"

down:
	docker compose down

logs:
	docker compose logs -f

ps:
	docker compose ps

migrate: up
	cd control-plane && php artisan migrate

fresh: up
	cd control-plane && php artisan migrate:fresh

test: test-unit

test-unit:
	cd control-plane && vendor/bin/phpunit --testsuite=Unit

test-feature: up
	cd control-plane && vendor/bin/phpunit --testsuite=Feature

test-acceptance: up
	cd control-plane && vendor/bin/phpunit --testsuite=Acceptance
```

- [ ] **Step 4: Create `README.md`**

```markdown
# EV Charger Current-Limit Control Plane

Implementation of the EV charger control plane described in [`spec.md`](spec.md).

## Documents

- **Business spec** (canonical): [`spec.md`](spec.md)
- **Design**: [`docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md`](docs/superpowers/specs/2026-05-11-ev-charger-control-plane-design.md)
- **Plans**: [`docs/superpowers/plans/`](docs/superpowers/plans/)

## Quick start

```bash
make up           # start postgres
make migrate      # run migrations
make test-unit    # pure-PHP unit suite (no DB needed)
```

## Layout

- `control-plane/` — main Laravel app
- `mock-ocpp-gateway/` — simulated OCPP gateway (added in Plan 3)
```

- [ ] **Step 5: Commit**

```bash
git add Makefile docker-compose.yml .gitignore README.md
git commit -m "chore: scaffold repo root with Makefile, docker-compose, README"
```

---

### Task 2: Scaffold the `control-plane/` Laravel app

**Files:**
- Create: `control-plane/` directory tree via Composer
- Modify: `control-plane/composer.json` (add ramsey/uuid; confirm PHPUnit)
- Modify: `control-plane/.env.example`
- Create: `control-plane/config/control_plane.php`
- Modify: `control-plane/phpunit.xml`

- [ ] **Step 1: Create the Laravel project**

Run from repo root. This may take 1–2 minutes:

```bash
composer create-project laravel/laravel control-plane "^12.0" --no-interaction --prefer-dist
```

Expected: `control-plane/` directory populated with a stock Laravel 12 app.

- [ ] **Step 2: Add `ramsey/uuid` to control-plane**

```bash
cd control-plane && composer require ramsey/uuid:"^4.7" --no-interaction
cd ..
```

Expected: `ramsey/uuid` added to `composer.json` and locked.

- [ ] **Step 3: Configure `.env.example` for Postgres**

Replace `control-plane/.env.example` with the following (preserve existing `APP_KEY`/`APP_NAME` if you prefer):

```env
APP_NAME=ControlPlane
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost:8000

LOG_CHANNEL=stack
LOG_LEVEL=debug

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=control_plane
DB_USERNAME=control_plane
DB_PASSWORD=control_plane

CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync

CONTROL_PLANE_SINGLE_POD=true
CONTROL_PLANE_POD_ID=local-pod-1
```

Then copy it to `.env`:

```bash
cp control-plane/.env.example control-plane/.env
cd control-plane && php artisan key:generate && cd ..
```

- [ ] **Step 4: Create `control-plane/config/control_plane.php`**

```php
<?php

return [
    'single_pod' => env('CONTROL_PLANE_SINGLE_POD', false),
    'pod_id'     => env('CONTROL_PLANE_POD_ID', gethostname() ?: 'unknown'),

    'shard_count' => 256,

    'outbox' => [
        'idle_poll_ms' => 50,
        'batch_size'   => 100,
    ],
    'scheduler' => [
        'idle_poll_ms' => 1000,
        'batch_size'   => 100,
    ],
    'reconciler' => [
        'idle_poll_ms' => 20,
        'concurrency'  => 50,
    ],
    'shards' => [
        'lease_ttl_seconds'       => 30,
        'renew_interval_seconds'  => 10,
    ],
    'audit' => [
        'buffer_size'     => 10_000,
        'flush_interval_ms' => 500,
        'batch_size'      => 1_000,
    ],
    'backoff' => [
        'start_ms' => 250,
        'cap_ms'   => 30_000,
    ],
    'gateway' => [
        'base_url'   => env('OCPP_GATEWAY_URL', 'http://mock-ocpp-gateway:8080'),
        'timeout_ms' => 5_000,
    ],
];
```

- [ ] **Step 5: Configure PHPUnit with three suites**

Replace `control-plane/phpunit.xml` with:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php"
         colors="true"
         processIsolation="false"
         stopOnFailure="false"
         executionOrder="depends,defects"
         beStrictAboutOutputDuringTests="true"
         failOnRisky="true"
         failOnWarning="true"
         cacheDirectory=".phpunit.cache">
    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="Feature">
            <directory>tests/Feature</directory>
        </testsuite>
        <testsuite name="Acceptance">
            <directory>tests/Acceptance</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory>app</directory>
        </include>
    </source>
    <php>
        <env name="APP_ENV" value="testing"/>
        <env name="DB_CONNECTION" value="pgsql"/>
        <env name="DB_DATABASE" value="control_plane_test"/>
        <env name="CACHE_STORE" value="array"/>
        <env name="SESSION_DRIVER" value="array"/>
        <env name="QUEUE_CONNECTION" value="sync"/>
    </php>
</phpunit>
```

- [ ] **Step 6: Update composer autoloading to include `tests/Unit/Fakes`**

Edit `control-plane/composer.json`. In the `autoload-dev` section, add:

```json
"autoload-dev": {
    "psr-4": {
        "Tests\\": "tests/",
        "App\\Tests\\Fakes\\": "tests/Unit/Fakes/"
    }
}
```

Then:

```bash
cd control-plane && composer dump-autoload && cd ..
```

- [ ] **Step 7: Create the empty test directories so PHPUnit doesn't fail**

```bash
mkdir -p control-plane/tests/Unit control-plane/tests/Feature control-plane/tests/Acceptance control-plane/tests/Unit/Fakes
```

- [ ] **Step 8: Sanity-check PHPUnit runs (with no tests yet)**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit && cd ..
```

Expected output: `No tests executed.` (exit 0). If you see a config error, fix `phpunit.xml`.

- [ ] **Step 9: Commit**

```bash
git add control-plane .gitignore
git commit -m "chore: scaffold control-plane Laravel app with Postgres + PHPUnit suites"
```

---

# Phase B — Postgres migrations (all tables)

We create migrations for every table the design defines, even though only the unit tests run in this plan. This locks the schema down and makes Plan 2's Eloquent repos straightforward. Smoke test at the end runs `migrate:fresh` against the real Postgres.

### Task 3: Migrations 1–3 (groups, chargers, rules)

**Files:**
- Create: `control-plane/database/migrations/2026_05_11_000001_create_groups_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000002_create_chargers_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000003_create_rules_table.php`

> **Note:** Laravel 12 ships UUID helpers via `$table->uuid('id')->primary()`. We use raw `DB::statement` for the partial unique index (§6.1) because the schema builder doesn't express partial indexes.

- [ ] **Step 1: groups migration**

`control-plane/database/migrations/2026_05_11_000001_create_groups_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->integer('max_amperes');
            $table->timestamps();
        });
        \Illuminate\Support\Facades\DB::statement('ALTER TABLE groups ADD CONSTRAINT groups_max_amperes_positive CHECK (max_amperes > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
```

- [ ] **Step 2: chargers migration**

`control-plane/database/migrations/2026_05_11_000002_create_chargers_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chargers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->string('name');
            $table->string('external_id')->unique();
            $table->integer('hardware_max_amperes');
            $table->boolean('confirmation_required')->default(false);
            $table->timestamps();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chargers');
    }
};
```

- [ ] **Step 3: rules migration (including the partial unique index — §6.1)**

`control-plane/database/migrations/2026_05_11_000003_create_rules_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->string('source');
            $table->string('type');                                  // RuleType backed enum value
            $table->integer('priority');
            $table->string('status')->default('active');             // 'active' | 'paused'
            $table->jsonb('params');
            $table->timestampTz('effective_from')->nullable();
            $table->timestampTz('effective_until')->nullable();
            $table->timestampTz('superseded_at')->nullable();
            $table->string('paused_by')->nullable();
            $table->text('pause_reason')->nullable();
            $table->timestampTz('paused_until')->nullable();
            $table->timestampsTz();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
        });

        // §6.1: at most one active (not-superseded) rule per (group, source).
        // Enforced in the store via a partial unique index — not just app code.
        DB::statement('
            CREATE UNIQUE INDEX rules_one_active_per_source
            ON rules (group_id, source)
            WHERE superseded_at IS NULL
        ');

        // §5.3 walk order index — descending priority, descending created_at.
        DB::statement('
            CREATE INDEX rules_active_by_group
            ON rules (group_id, priority DESC, created_at DESC)
            WHERE superseded_at IS NULL AND status = \'active\'
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('rules');
    }
};
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/database/migrations/2026_05_11_000001_create_groups_table.php \
        control-plane/database/migrations/2026_05_11_000002_create_chargers_table.php \
        control-plane/database/migrations/2026_05_11_000003_create_rules_table.php
git commit -m "feat(db): create groups, chargers, rules tables with partial unique index"
```

---

### Task 4: Migrations 4–7 (state, schedules, audit)

**Files:**
- Create: `control-plane/database/migrations/2026_05_11_000004_create_desired_states_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000005_create_applied_states_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000006_create_scheduled_reconciles_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000007_create_audit_events_table.php`

- [ ] **Step 1: desired_states**

`control-plane/database/migrations/2026_05_11_000004_create_desired_states_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('desired_states', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->integer('amperes');
            $table->uuid('source_rule_id')->nullable();
            $table->timestampTz('updated_at');

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
            $table->foreign('source_rule_id')->references('id')->on('rules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desired_states');
    }
};
```

- [ ] **Step 2: applied_states**

`control-plane/database/migrations/2026_05_11_000005_create_applied_states_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('applied_states', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->integer('amperes')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->integer('retry_count')->default(0);
            $table->text('last_error')->nullable();
            $table->boolean('dirty')->default(false);
            $table->timestampTz('next_attempt_at')->nullable();

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applied_states');
    }
};
```

- [ ] **Step 3: scheduled_reconciles**

`control-plane/database/migrations/2026_05_11_000006_create_scheduled_reconciles_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduled_reconciles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->timestampTz('fire_at');
            $table->string('reason');
            $table->uuid('source_rule_id')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('fired_at')->nullable();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
            $table->foreign('source_rule_id')->references('id')->on('rules')->cascadeOnDelete();
        });

        DB::statement('
            CREATE INDEX scheduled_reconciles_due
            ON scheduled_reconciles (fire_at)
            WHERE fired_at IS NULL
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_reconciles');
    }
};
```

- [ ] **Step 4: audit_events**

`control-plane/database/migrations/2026_05_11_000007_create_audit_events_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type');
            $table->uuid('charger_id')->nullable();
            $table->uuid('group_id')->nullable();
            $table->uuid('rule_id')->nullable();
            $table->jsonb('payload');
            $table->timestampTz('occurred_at')->useCurrent();

            $table->index(['charger_id', 'occurred_at']);
            $table->index(['rule_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
```

- [ ] **Step 5: Commit**

```bash
git add control-plane/database/migrations/2026_05_11_000004_create_desired_states_table.php \
        control-plane/database/migrations/2026_05_11_000005_create_applied_states_table.php \
        control-plane/database/migrations/2026_05_11_000006_create_scheduled_reconciles_table.php \
        control-plane/database/migrations/2026_05_11_000007_create_audit_events_table.php
git commit -m "feat(db): create desired/applied state, scheduled reconciles, audit events tables"
```

---

### Task 5: Migrations 8–10 (outbox, work queue, shard leases)

**Files:**
- Create: `control-plane/database/migrations/2026_05_11_000008_create_outbox_events_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000009_create_charger_work_queue_table.php`
- Create: `control-plane/database/migrations/2026_05_11_000010_create_shard_leases_table.php`

- [ ] **Step 1: outbox_events**

`control-plane/database/migrations/2026_05_11_000008_create_outbox_events_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type');                                  // 'rule_changed' | 'desired_changed'
            $table->uuid('group_id');
            $table->jsonb('payload');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
        });

        DB::statement('
            CREATE INDEX outbox_unprocessed
            ON outbox_events (group_id, id)
            WHERE processed_at IS NULL
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
```

- [ ] **Step 2: charger_work_queue**

`control-plane/database/migrations/2026_05_11_000009_create_charger_work_queue_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('charger_work_queue', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->timestampTz('enqueued_at')->useCurrent();
            $table->timestampTz('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->boolean('dirty')->default(false);
            $table->timestampTz('next_attempt_at')->nullable();

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charger_work_queue');
    }
};
```

- [ ] **Step 3: shard_leases**

`control-plane/database/migrations/2026_05_11_000010_create_shard_leases_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('shard_leases', function (Blueprint $table) {
            $table->integer('shard_id')->primary();
            $table->string('owner_pod')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('renewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shard_leases');
    }
};
```

- [ ] **Step 4: Smoke-test the entire schema**

```bash
make up
cd control-plane && php artisan migrate:fresh --force && cd ..
```

Expected: every migration runs without error. `psql` check:

```bash
docker compose exec -T postgres psql -U control_plane -d control_plane -c "\dt"
```

Expected: 12 tables (10 application tables + `migrations` + `failed_jobs`). Then verify the partial unique index exists:

```bash
docker compose exec -T postgres psql -U control_plane -d control_plane \
  -c "\di+ rules_one_active_per_source"
```

Expected: index listed with `WHERE (superseded_at IS NULL)` in the index expression.

- [ ] **Step 5: Commit**

```bash
git add control-plane/database/migrations/2026_05_11_000008_create_outbox_events_table.php \
        control-plane/database/migrations/2026_05_11_000009_create_charger_work_queue_table.php \
        control-plane/database/migrations/2026_05_11_000010_create_shard_leases_table.php
git commit -m "feat(db): create outbox, charger_work_queue, shard_leases tables"
```

---

# Phase C — Domain `Common` (value objects + Clock)

This phase introduces the foundational value objects and the `Clock` abstraction. Pure PHP. Strictest TDD discipline — these classes are tiny and their tests are exhaustive.

> **Architectural notes**
> - **Value Object** pattern: `Amperes` and the `*Id` classes wrap primitive types so you cannot accidentally pass a `GroupId` where a `ChargerId` is expected. Immutable.
> - **Dependency Inversion** for time: `Clock` is an interface. Production binds `SystemClock`; tests bind `FakeClock`. No `Carbon::now()` calls anywhere outside `SystemClock`.

### Task 6: `Amperes` value object

**Files:**
- Create: `control-plane/app/Domain/Common/Amperes.php`
- Create: `control-plane/app/Domain/Common/Exceptions/InvalidAmperesException.php`
- Test: `control-plane/tests/Unit/Common/AmperesTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Common/AmperesTest.php`:

```php
<?php

namespace Tests\Unit\Common;

use App\Domain\Common\Amperes;
use App\Domain\Common\Exceptions\InvalidAmperesException;
use PHPUnit\Framework\TestCase;

final class AmperesTest extends TestCase
{
    public function test_constructs_with_non_negative_integer(): void
    {
        $this->assertSame(0,  (new Amperes(0))->value);
        $this->assertSame(32, (new Amperes(32))->value);
    }

    public function test_rejects_negative_values(): void
    {
        $this->expectException(InvalidAmperesException::class);
        new Amperes(-1);
    }

    public function test_min_returns_the_smaller(): void
    {
        $a = new Amperes(10);
        $b = new Amperes(20);
        $this->assertSame(10, $a->min($b)->value);
        $this->assertSame(10, $b->min($a)->value);
    }

    public function test_is_zero(): void
    {
        $this->assertTrue((new Amperes(0))->isZero());
        $this->assertFalse((new Amperes(1))->isZero());
    }

    public function test_equality_by_value(): void
    {
        $this->assertTrue((new Amperes(15))->equals(new Amperes(15)));
        $this->assertFalse((new Amperes(15))->equals(new Amperes(16)));
    }
}
```

- [ ] **Step 2: Run the test and verify it fails**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=AmperesTest && cd ..
```

Expected: errors — `Class "App\Domain\Common\Amperes" not found`.

- [ ] **Step 3: Implement `InvalidAmperesException`**

`control-plane/app/Domain/Common/Exceptions/InvalidAmperesException.php`:

```php
<?php

namespace App\Domain\Common\Exceptions;

final class InvalidAmperesException extends \DomainException {}
```

- [ ] **Step 4: Implement `Amperes`**

`control-plane/app/Domain/Common/Amperes.php`:

```php
<?php

namespace App\Domain\Common;

use App\Domain\Common\Exceptions\InvalidAmperesException;

final readonly class Amperes
{
    public function __construct(public int $value)
    {
        if ($value < 0) {
            throw new InvalidAmperesException("Amperes must be non-negative, got: $value");
        }
    }

    public function min(Amperes $other): Amperes
    {
        return $this->value <= $other->value ? $this : $other;
    }

    public function isZero(): bool
    {
        return $this->value === 0;
    }

    public function equals(Amperes $other): bool
    {
        return $this->value === $other->value;
    }
}
```

- [ ] **Step 5: Run the test and verify it passes**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=AmperesTest && cd ..
```

Expected: `OK (5 tests, 8 assertions)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Domain/Common/Amperes.php \
        control-plane/app/Domain/Common/Exceptions/InvalidAmperesException.php \
        control-plane/tests/Unit/Common/AmperesTest.php
git commit -m "feat(domain): add Amperes value object with non-negative invariant"
```

---

### Task 7: ID value objects (`GroupId`, `ChargerId`, `RuleId`)

**Files:**
- Create: `control-plane/app/Domain/Common/GroupId.php`
- Create: `control-plane/app/Domain/Common/ChargerId.php`
- Create: `control-plane/app/Domain/Common/RuleId.php`
- Test: `control-plane/tests/Unit/Common/IdTest.php`

> Three near-identical classes; we test them in one file via a data provider. Each is a thin UUID wrapper preventing accidental cross-type assignment.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Common/IdTest.php`:

```php
<?php

namespace Tests\Unit\Common;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class IdTest extends TestCase
{
    /** @return iterable<string, array{class-string<\stringable>}> */
    public static function idClasses(): iterable
    {
        yield 'GroupId'   => [GroupId::class];
        yield 'ChargerId' => [ChargerId::class];
        yield 'RuleId'    => [RuleId::class];
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_accepts_valid_uuid(string $class): void
    {
        $uuid = Uuid::uuid4()->toString();
        $id   = new $class($uuid);
        $this->assertSame($uuid, $id->uuid);
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_rejects_invalid_uuid(string $class): void
    {
        $this->expectException(InvalidArgumentException::class);
        new $class('not-a-uuid');
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_equality(string $class): void
    {
        $uuid = Uuid::uuid4()->toString();
        $a = new $class($uuid);
        $b = new $class($uuid);
        $c = new $class(Uuid::uuid4()->toString());
        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($c));
    }

    public function test_generate_creates_new_uuid(): void
    {
        $a = GroupId::generate();
        $b = GroupId::generate();
        $this->assertNotSame($a->uuid, $b->uuid);
        $this->assertTrue(Uuid::isValid($a->uuid));
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=IdTest && cd ..
```

Expected: class-not-found errors.

- [ ] **Step 3: Implement `GroupId`**

`control-plane/app/Domain/Common/GroupId.php`:

```php
<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class GroupId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid GroupId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(GroupId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
```

- [ ] **Step 4: Implement `ChargerId`**

`control-plane/app/Domain/Common/ChargerId.php`:

```php
<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class ChargerId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid ChargerId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(ChargerId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
```

- [ ] **Step 5: Implement `RuleId`**

`control-plane/app/Domain/Common/RuleId.php`:

```php
<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class RuleId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid RuleId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(RuleId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
```

- [ ] **Step 6: Run tests and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=IdTest && cd ..
```

Expected: `OK (10 tests, …)` — 3 classes × 3 data-provider tests + 1 generator test.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Domain/Common/GroupId.php \
        control-plane/app/Domain/Common/ChargerId.php \
        control-plane/app/Domain/Common/RuleId.php \
        control-plane/tests/Unit/Common/IdTest.php
git commit -m "feat(domain): add GroupId / ChargerId / RuleId UUID value objects"
```

---

### Task 8: `Clock` interface, `SystemClock`, `FakeClock` test helper

**Files:**
- Create: `control-plane/app/Domain/Common/Clock.php`
- Create: `control-plane/app/Domain/Common/SystemClock.php`
- Create: `control-plane/tests/Unit/Common/FakeClock.php`
- Test: `control-plane/tests/Unit/Common/SystemClockTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Common/SystemClockTest.php`:

```php
<?php

namespace Tests\Unit\Common;

use App\Domain\Common\SystemClock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase
{
    public function test_now_returns_carbon_immutable_close_to_real_time(): void
    {
        $clock = new SystemClock();
        $before = microtime(true);
        $now    = $clock->now();
        $after  = microtime(true);

        $this->assertInstanceOf(CarbonImmutable::class, $now);
        $this->assertGreaterThanOrEqual($before, $now->getTimestamp() + $now->micro / 1_000_000);
        $this->assertLessThanOrEqual($after, $now->getTimestamp() + $now->micro / 1_000_000);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=SystemClockTest && cd ..
```

Expected: class-not-found.

- [ ] **Step 3: Implement `Clock` interface**

`control-plane/app/Domain/Common/Clock.php`:

```php
<?php

namespace App\Domain\Common;

use Carbon\CarbonImmutable;

interface Clock
{
    public function now(): CarbonImmutable;
}
```

- [ ] **Step 4: Implement `SystemClock`**

`control-plane/app/Domain/Common/SystemClock.php`:

```php
<?php

namespace App\Domain\Common;

use Carbon\CarbonImmutable;

final class SystemClock implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }
}
```

- [ ] **Step 5: Implement `FakeClock` (test helper, lives in `tests/Unit/Common/`)**

`control-plane/tests/Unit/Common/FakeClock.php`:

```php
<?php

namespace Tests\Unit\Common;

use App\Domain\Common\Clock;
use Carbon\CarbonImmutable;

final class FakeClock implements Clock
{
    private CarbonImmutable $now;

    public function __construct(string|CarbonImmutable $initialTime = '2026-05-11T12:00:00+00:00')
    {
        $this->now = $initialTime instanceof CarbonImmutable
            ? $initialTime
            : CarbonImmutable::parse($initialTime);
    }

    public function now(): CarbonImmutable
    {
        return $this->now;
    }

    public function set(string|CarbonImmutable $when): void
    {
        $this->now = $when instanceof CarbonImmutable ? $when : CarbonImmutable::parse($when);
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->add($interval);
    }
}
```

- [ ] **Step 6: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=SystemClockTest && cd ..
```

Expected: `OK (1 test, 3 assertions)`.

- [ ] **Step 7: Commit**

```bash
git add control-plane/app/Domain/Common/Clock.php \
        control-plane/app/Domain/Common/SystemClock.php \
        control-plane/tests/Unit/Common/SystemClockTest.php \
        control-plane/tests/Unit/Common/FakeClock.php
git commit -m "feat(domain): add Clock interface, SystemClock, FakeClock test helper"
```

---

# Phase D — Entities (Group, Charger, Rule)

Lean entities. Behavior lives in domain services and strategies, not on entities. We don't write tests for plain getter-only constructors; we test entities **through** the services and strategies that use them.

### Task 9: `Group` and `GroupRepository`

**Files:**
- Create: `control-plane/app/Domain/Group/Group.php`
- Create: `control-plane/app/Domain/Group/GroupRepository.php`

- [ ] **Step 1: Implement `Group`**

`control-plane/app/Domain/Group/Group.php`:

```php
<?php

namespace App\Domain\Group;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use Carbon\CarbonImmutable;

final readonly class Group
{
    public function __construct(
        public GroupId $id,
        public string $name,
        public Amperes $maxAmperes,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    public static function new(GroupId $id, string $name, Amperes $maxAmperes, CarbonImmutable $now): self
    {
        return new self($id, $name, $maxAmperes, $now, $now);
    }
}
```

- [ ] **Step 2: Implement `GroupRepository` interface**

`control-plane/app/Domain/Group/GroupRepository.php`:

```php
<?php

namespace App\Domain\Group;

use App\Domain\Common\GroupId;

interface GroupRepository
{
    public function get(GroupId $id): Group;            // throws GroupNotFoundException
    public function save(Group $group): void;
    public function delete(GroupId $id): void;          // cascades per §3.1
}
```

Also add the exception class:

`control-plane/app/Domain/Group/GroupNotFoundException.php`:

```php
<?php

namespace App\Domain\Group;

final class GroupNotFoundException extends \DomainException {}
```

- [ ] **Step 3: Commit (no tests — exercised in resolver tests)**

```bash
git add control-plane/app/Domain/Group/
git commit -m "feat(domain): add Group entity and GroupRepository interface"
```

---

### Task 10: `Charger` and `ChargerRepository`

**Files:**
- Create: `control-plane/app/Domain/Charger/Charger.php`
- Create: `control-plane/app/Domain/Charger/ChargerRepository.php`
- Create: `control-plane/app/Domain/Charger/ChargerNotFoundException.php`

- [ ] **Step 1: Implement `Charger`**

`control-plane/app/Domain/Charger/Charger.php`:

```php
<?php

namespace App\Domain\Charger;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use Carbon\CarbonImmutable;

final readonly class Charger
{
    public function __construct(
        public ChargerId $id,
        public GroupId $groupId,
        public string $name,
        public string $externalId,
        public Amperes $hardwareMax,
        public bool $confirmationRequired,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}
}
```

- [ ] **Step 2: Implement `ChargerRepository` interface**

`control-plane/app/Domain/Charger/ChargerRepository.php`:

```php
<?php

namespace App\Domain\Charger;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;

interface ChargerRepository
{
    public function byId(ChargerId $id): Charger;
    /** @return Charger[] keyed by ChargerId::uuid */
    public function forGroup(GroupId $groupId): array;
    public function save(Charger $c): void;
}
```

- [ ] **Step 3: Implement the exception**

`control-plane/app/Domain/Charger/ChargerNotFoundException.php`:

```php
<?php

namespace App\Domain\Charger;

final class ChargerNotFoundException extends \DomainException {}
```

- [ ] **Step 4: Commit**

```bash
git add control-plane/app/Domain/Charger/
git commit -m "feat(domain): add Charger entity and ChargerRepository interface"
```

---

### Task 11: `RuleType` and `RuleStatus` enums

**Files:**
- Create: `control-plane/app/Domain/Rule/RuleType.php`
- Create: `control-plane/app/Domain/Rule/RuleStatus.php`
- Test: `control-plane/tests/Unit/Rule/RuleEnumsTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/RuleEnumsTest.php`:

```php
<?php

namespace Tests\Unit\Rule;

use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use PHPUnit\Framework\TestCase;

final class RuleEnumsTest extends TestCase
{
    public function test_rule_type_values(): void
    {
        $this->assertSame('fixed_cap',     RuleType::FixedCap->value);
        $this->assertSame('even_split',    RuleType::EvenSplit->value);
        $this->assertSame('exclude',       RuleType::Exclude->value);
        $this->assertSame('reserve',       RuleType::Reserve->value);
        $this->assertSame('scheduled_cap', RuleType::ScheduledCap->value);
    }

    public function test_rule_type_count_matches_spec(): void
    {
        // §4 — five rule types, no more.
        $this->assertCount(5, RuleType::cases());
    }

    public function test_rule_status_values(): void
    {
        $this->assertSame('active', RuleStatus::Active->value);
        $this->assertSame('paused', RuleStatus::Paused->value);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=RuleEnumsTest && cd ..
```

Expected: class-not-found.

- [ ] **Step 3: Implement `RuleType`**

`control-plane/app/Domain/Rule/RuleType.php`:

```php
<?php

namespace App\Domain\Rule;

enum RuleType: string
{
    case FixedCap     = 'fixed_cap';
    case EvenSplit    = 'even_split';
    case Exclude      = 'exclude';
    case Reserve      = 'reserve';
    case ScheduledCap = 'scheduled_cap';
}
```

- [ ] **Step 4: Implement `RuleStatus`**

`control-plane/app/Domain/Rule/RuleStatus.php`:

```php
<?php

namespace App\Domain\Rule;

enum RuleStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
}
```

- [ ] **Step 5: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=RuleEnumsTest && cd ..
```

Expected: `OK (3 tests, 8 assertions)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Domain/Rule/RuleType.php \
        control-plane/app/Domain/Rule/RuleStatus.php \
        control-plane/tests/Unit/Rule/RuleEnumsTest.php
git commit -m "feat(domain): add RuleType and RuleStatus backed enums"
```

---

### Task 12: `Rule` entity

**Files:**
- Create: `control-plane/app/Domain/Rule/Rule.php`
- Create: `control-plane/app/Domain/Rule/RuleNotFoundException.php`

- [ ] **Step 1: Implement `Rule`**

`control-plane/app/Domain/Rule/Rule.php`:

```php
<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class Rule
{
    public function __construct(
        public RuleId $id,
        public GroupId $groupId,
        public string $source,
        public RuleType $type,
        public int $priority,
        public RuleStatus $status,
        /** @var array<string, mixed> validated params */
        public array $params,
        public ?CarbonImmutable $effectiveFrom,
        public ?CarbonImmutable $effectiveUntil,
        public ?CarbonImmutable $supersededAt,
        public ?string $pausedBy,
        public ?string $pauseReason,
        public ?CarbonImmutable $pausedUntil,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    public static function new(
        RuleId $id,
        GroupId $groupId,
        string $source,
        RuleType $type,
        int $priority,
        array $params,
        ?CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
        CarbonImmutable $now,
    ): self {
        return new self(
            $id, $groupId, $source, $type, $priority,
            RuleStatus::Active,
            $params,
            $effectiveFrom, $effectiveUntil,
            supersededAt: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }
}
```

- [ ] **Step 2: Implement the exception**

`control-plane/app/Domain/Rule/RuleNotFoundException.php`:

```php
<?php

namespace App\Domain\Rule;

final class RuleNotFoundException extends \DomainException {}
```

- [ ] **Step 3: Commit (exercised via strategy tests)**

```bash
git add control-plane/app/Domain/Rule/Rule.php \
        control-plane/app/Domain/Rule/RuleNotFoundException.php
git commit -m "feat(domain): add Rule entity"
```

---

### Task 13: `RuleRepository` interface

**Files:**
- Create: `control-plane/app/Domain/Rule/RuleRepository.php`
- Create: `control-plane/app/Domain/Rule/SupersedeResult.php`
- Create: `control-plane/app/Domain/Rule/ConcurrentRuleWriteException.php`

- [ ] **Step 1: Implement `SupersedeResult`**

`control-plane/app/Domain/Rule/SupersedeResult.php`:

```php
<?php

namespace App\Domain\Rule;

final readonly class SupersedeResult
{
    public function __construct(public int $supersededCount) {}
}
```

- [ ] **Step 2: Implement `ConcurrentRuleWriteException`**

`control-plane/app/Domain/Rule/ConcurrentRuleWriteException.php`:

```php
<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;

final class ConcurrentRuleWriteException extends \RuntimeException
{
    public function __construct(
        public readonly string $source,
        public readonly GroupId $groupId,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            "Concurrent write for (group={$groupId->uuid}, source={$source})",
            previous: $previous,
        );
    }
}
```

- [ ] **Step 3: Implement `RuleRepository` interface**

`control-plane/app/Domain/Rule/RuleRepository.php`:

```php
<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

interface RuleRepository
{
    /**
     * Active (non-superseded) rules for this group, ordered DESC by priority
     * then DESC by created_at. Order is part of the contract — see §5.3 step 2.
     *
     * @return Rule[]
     */
    public function activeForGroup(GroupId $g): array;

    public function byId(RuleId $id): Rule;

    /**
     * §6.2: in one transaction, supersede any existing active rule with the
     * same (group, source) AND insert this new rule. The store enforces
     * uniqueness via the partial unique index (§6.1).
     *
     * @throws ConcurrentRuleWriteException on store-level uniqueness violation.
     */
    public function supersedeAndInsert(Rule $new): SupersedeResult;

    public function update(Rule $rule): void;

    public function setStatus(
        RuleId $id,
        RuleStatus $status,
        ?string $by,
        ?string $reason,
        ?CarbonImmutable $until,
        CarbonImmutable $now,
    ): void;

    public function softDelete(RuleId $id, CarbonImmutable $now): void;
}
```

- [ ] **Step 4: Commit (interface only; implementation in Plan 2)**

```bash
git add control-plane/app/Domain/Rule/RuleRepository.php \
        control-plane/app/Domain/Rule/SupersedeResult.php \
        control-plane/app/Domain/Rule/ConcurrentRuleWriteException.php
git commit -m "feat(domain): add RuleRepository interface with supersede-and-insert contract"
```

---

# Phase E — Resolver state types

### Task 14: `Allocation` and `DesiredStateMap`

**Files:**
- Create: `control-plane/app/Domain/Resolver/Allocation.php`
- Create: `control-plane/app/Domain/Resolver/DesiredStateMap.php`
- Test: `control-plane/tests/Unit/Resolver/DesiredStateMapTest.php`

> `Allocation` = amperes for one charger plus optional source-rule attribution. `DesiredStateMap` = chargerId-uuid → `Allocation`. Both immutable; `DesiredStateMap` exposes simple read operations (get, all, equals, changedFrom). Used by `ResolutionContext::result()` and later by `DesiredStateDiff`.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Resolver/DesiredStateMapTest.php`:

```php
<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateMap;
use PHPUnit\Framework\TestCase;

final class DesiredStateMapTest extends TestCase
{
    public function test_get_returns_allocation(): void
    {
        $cid = ChargerId::generate();
        $rid = RuleId::generate();
        $map = new DesiredStateMap([$cid->uuid => new Allocation(new Amperes(20), $rid)]);

        $alloc = $map->get($cid);
        $this->assertSame(20, $alloc->amperes->value);
        $this->assertTrue($alloc->sourceRuleId?->equals($rid));
    }

    public function test_get_throws_when_absent(): void
    {
        $map = new DesiredStateMap([]);
        $this->expectException(\OutOfBoundsException::class);
        $map->get(ChargerId::generate());
    }

    public function test_all_returns_keyed_array(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $map = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(5), null),
            $c2->uuid => new Allocation(new Amperes(10), null),
        ]);
        $all = $map->all();
        $this->assertCount(2, $all);
        $this->assertArrayHasKey($c1->uuid, $all);
    }

    public function test_equals_compares_by_amperes_and_source_rule(): void
    {
        $c = ChargerId::generate();
        $r = RuleId::generate();
        $a = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), $r)]);
        $b = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), $r)]);
        $diffAmps = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(6), $r)]);
        $diffSrc  = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), RuleId::generate())]);

        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($diffAmps));
        $this->assertFalse($a->equals($diffSrc));
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=DesiredStateMapTest && cd ..
```

- [ ] **Step 3: Implement `Allocation`**

`control-plane/app/Domain/Resolver/Allocation.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\RuleId;

final readonly class Allocation
{
    public function __construct(
        public Amperes $amperes,
        public ?RuleId $sourceRuleId,
    ) {}

    public function equals(Allocation $other): bool
    {
        if (!$this->amperes->equals($other->amperes)) return false;
        if ($this->sourceRuleId === null && $other->sourceRuleId === null) return true;
        if ($this->sourceRuleId === null || $other->sourceRuleId === null) return false;
        return $this->sourceRuleId->equals($other->sourceRuleId);
    }
}
```

- [ ] **Step 4: Implement `DesiredStateMap`**

`control-plane/app/Domain/Resolver/DesiredStateMap.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Common\ChargerId;

final readonly class DesiredStateMap
{
    /** @param array<string, Allocation> $allocations keyed by ChargerId::uuid */
    public function __construct(public array $allocations) {}

    public function get(ChargerId $id): Allocation
    {
        if (!isset($this->allocations[$id->uuid])) {
            throw new \OutOfBoundsException("No allocation for charger {$id->uuid}");
        }
        return $this->allocations[$id->uuid];
    }

    /** @return array<string, Allocation> */
    public function all(): array
    {
        return $this->allocations;
    }

    public function equals(DesiredStateMap $other): bool
    {
        if (array_keys($this->allocations) !== array_keys($other->allocations)) return false;
        foreach ($this->allocations as $k => $a) {
            if (!$a->equals($other->allocations[$k])) return false;
        }
        return true;
    }
}
```

- [ ] **Step 5: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=DesiredStateMapTest && cd ..
```

Expected: `OK (4 tests, …)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Domain/Resolver/Allocation.php \
        control-plane/app/Domain/Resolver/DesiredStateMap.php \
        control-plane/tests/Unit/Resolver/DesiredStateMapTest.php
git commit -m "feat(domain): add Allocation and DesiredStateMap value objects"
```

---

### Task 15: `ResolutionContext`

**Files:**
- Create: `control-plane/app/Domain/Resolver/ResolutionContext.php`
- Test: `control-plane/tests/Unit/Resolver/ResolutionContextTest.php`

> The mutable state object shared across the Chain-of-Responsibility walk. Tracks claimed chargers, remaining budget, and per-charger allocations. Starts every charger at its hardware max with no attribution (§5.3 step 1).

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Resolver/ResolutionContextTest.php`:

```php
<?php

namespace Tests\Unit\Resolver;

use App\Domain\Charger\Charger;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Resolver\ResolutionContext;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class ResolutionContextTest extends TestCase
{
    private function group(int $maxAmperes): Group
    {
        return Group::new(GroupId::generate(), 'G', new Amperes($maxAmperes), CarbonImmutable::now());
    }

    private function charger(GroupId $gid, int $hwMax): Charger
    {
        $now = CarbonImmutable::now();
        return new Charger(
            id: ChargerId::generate(),
            groupId: $gid,
            name: 'C',
            externalId: 'ext-'.bin2hex(random_bytes(4)),
            hardwareMax: new Amperes($hwMax),
            confirmationRequired: false,
            createdAt: $now, updatedAt: $now,
        );
    }

    public function test_initial_state_defaults_every_charger_to_hardware_max(): void
    {
        $g  = $this->group(200);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 16);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);

        $result = $ctx->result();
        $this->assertSame(32, $result->get($a->id)->amperes->value);
        $this->assertSame(16, $result->get($b->id)->amperes->value);
        $this->assertNull($result->get($a->id)->sourceRuleId);
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_claim_consuming_budget_subtracts_and_marks_claimed(): void
    {
        $g  = $this->group(200);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);

        $rid = RuleId::generate();
        $ctx->claim($a->id, 20, $rid, consumesBudget: true);

        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertFalse($ctx->isClaimed($b->id));
        $this->assertSame(180, $ctx->remainingBudget());
        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rid));
    }

    public function test_claim_not_consuming_budget_keeps_budget_for_others(): void
    {
        $g   = $this->group(200);
        $a   = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);

        // Exclude semantics — §4.3, §5.3, §S5: target -> 0, budget unchanged.
        $ctx->claim($a->id, 0, RuleId::generate(), consumesBudget: false);
        $this->assertSame(200, $ctx->remainingBudget());
        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);
    }

    public function test_claiming_twice_throws(): void
    {
        $g   = $this->group(100);
        $a   = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $this->expectException(\LogicException::class);
        $ctx->claim($a->id, 5, null, consumesBudget: true);
    }

    public function test_unclaimed_chargers_returns_only_unclaimed(): void
    {
        $g  = $this->group(100);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 32);
        $c  = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [
            $a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c,
        ]);
        $ctx->claim($b->id, 16, null, consumesBudget: true);

        $unclaimed = $ctx->unclaimedChargers();
        $ids = array_map(fn(Charger $c) => $c->id->uuid, $unclaimed);
        $this->assertContains($a->id->uuid, $ids);
        $this->assertContains($c->id->uuid, $ids);
        $this->assertNotContains($b->id->uuid, $ids);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ResolutionContextTest && cd ..
```

- [ ] **Step 3: Implement `ResolutionContext`**

`control-plane/app/Domain/Resolver/ResolutionContext.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Charger\Charger;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;

final class ResolutionContext
{
    /** @var array<string, Allocation> chargerId.uuid => Allocation */
    private array $allocations = [];

    /** @var array<string, true> chargerId.uuid => true */
    private array $claimed = [];

    private int $remainingBudget;

    /**
     * @param Group $group
     * @param array<string, Charger> $chargers keyed by ChargerId::uuid
     */
    public function __construct(
        public readonly Group $group,
        public readonly array $chargers,
    ) {
        // §5.3 step 1: every charger defaults to its hardware max, no attribution.
        foreach ($chargers as $c) {
            $this->allocations[$c->id->uuid] = new Allocation($c->hardwareMax, null);
        }
        $this->remainingBudget = $group->maxAmperes->value;
    }

    public function isClaimed(ChargerId $id): bool
    {
        return isset($this->claimed[$id->uuid]);
    }

    public function claim(ChargerId $id, int $amperes, ?RuleId $by, bool $consumesBudget): void
    {
        if (isset($this->claimed[$id->uuid])) {
            throw new \LogicException("Charger {$id->uuid} already claimed");
        }
        $this->allocations[$id->uuid] = new Allocation(new Amperes($amperes), $by);
        $this->claimed[$id->uuid] = true;
        if ($consumesBudget) {
            $this->remainingBudget -= $amperes;
        }
    }

    /** @return Charger[] */
    public function unclaimedChargers(): array
    {
        $out = [];
        foreach ($this->chargers as $c) {
            if (!isset($this->claimed[$c->id->uuid])) {
                $out[] = $c;
            }
        }
        return $out;
    }

    public function remainingBudget(): int
    {
        return $this->remainingBudget;
    }

    public function setRemainingBudget(int $value): void
    {
        $this->remainingBudget = $value;
    }

    public function result(): DesiredStateMap
    {
        return new DesiredStateMap($this->allocations);
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ResolutionContextTest && cd ..
```

Expected: `OK (5 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Resolver/ResolutionContext.php \
        control-plane/tests/Unit/Resolver/ResolutionContextTest.php
git commit -m "feat(domain): add ResolutionContext (chain-of-responsibility state)"
```

---

# Phase F — Strategy pattern (rule strategies)

> **Strategy + Factory + Open/Closed:** `RuleStrategy` is the interface. Five implementations interpret each rule type per §4. `RuleStrategyRegistry` maps `RuleType` → strategy. Adding a new rule type (§4.6) = one new strategy class + one `register()` call — no change to the resolver. The `Strategies` namespace is the entire surface area engineers touch when extending rule types.

### Task 16: `RuleStrategy` interface and `InvalidRuleParamsException`

**Files:**
- Create: `control-plane/app/Domain/Rule/RuleStrategy.php`
- Create: `control-plane/app/Domain/Rule/Exceptions/InvalidRuleParamsException.php`
- Create: `control-plane/app/Domain/Rule/Exceptions/UnknownRuleTypeException.php`

- [ ] **Step 1: Implement `InvalidRuleParamsException`**

`control-plane/app/Domain/Rule/Exceptions/InvalidRuleParamsException.php`:

```php
<?php

namespace App\Domain\Rule\Exceptions;

final class InvalidRuleParamsException extends \DomainException
{
    /** @param array<string, string> $fieldErrors field name -> message */
    public function __construct(string $message, public readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }
}
```

- [ ] **Step 2: Implement `UnknownRuleTypeException`**

`control-plane/app/Domain/Rule/Exceptions/UnknownRuleTypeException.php`:

```php
<?php

namespace App\Domain\Rule\Exceptions;

use App\Domain\Rule\RuleType;

final class UnknownRuleTypeException extends \DomainException
{
    public function __construct(public readonly RuleType $type)
    {
        parent::__construct("No strategy registered for rule type: {$type->value}");
    }
}
```

- [ ] **Step 3: Implement `RuleStrategy` interface**

`control-plane/app/Domain/Rule/RuleStrategy.php`:

```php
<?php

namespace App\Domain\Rule;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use Carbon\CarbonImmutable;

interface RuleStrategy
{
    public function type(): RuleType;

    /**
     * Validate & normalize the type-specific params from JSON input.
     *
     * @param array<string, mixed> $params raw input
     * @return array<string, mixed> validated/normalized
     * @throws \App\Domain\Rule\Exceptions\InvalidRuleParamsException
     */
    public function validateParams(array $params): array;

    /**
     * Mutate the context per this rule's directive (§5.3).
     * MUST be a no-op if the rule cannot apply at the current clock time
     * (e.g. ScheduledCap outside any period).
     */
    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void;

    /**
     * Time boundaries at which the resolver must re-run (§6.6).
     * Yield CarbonImmutable values for every threshold relevant to THIS rule
     * (e.g. every period from/to for a scheduled cap).
     *
     * @return iterable<CarbonImmutable>
     */
    public function timeBoundaries(Rule $rule): iterable;
}
```

- [ ] **Step 4: Commit (interface only — no tests yet)**

```bash
git add control-plane/app/Domain/Rule/RuleStrategy.php \
        control-plane/app/Domain/Rule/Exceptions/
git commit -m "feat(domain): add RuleStrategy interface and related exceptions"
```

---

### Task 17: `RuleStrategyRegistry` (Factory)

**Files:**
- Create: `control-plane/app/Domain/Rule/RuleStrategyRegistry.php`
- Test: `control-plane/tests/Unit/Rule/RuleStrategyRegistryTest.php`

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/RuleStrategyRegistryTest.php`:

```php
<?php

namespace Tests\Unit\Rule;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\UnknownRuleTypeException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\Rule\RuleType;
use PHPUnit\Framework\TestCase;

final class RuleStrategyRegistryTest extends TestCase
{
    public function test_returns_registered_strategy(): void
    {
        $s = $this->stubStrategy(RuleType::FixedCap);
        $r = new RuleStrategyRegistry([$s]);
        $this->assertSame($s, $r->for(RuleType::FixedCap));
    }

    public function test_throws_when_no_strategy_registered(): void
    {
        $r = new RuleStrategyRegistry([]);
        $this->expectException(UnknownRuleTypeException::class);
        $r->for(RuleType::FixedCap);
    }

    public function test_rejects_duplicate_registration(): void
    {
        $a = $this->stubStrategy(RuleType::FixedCap);
        $b = $this->stubStrategy(RuleType::FixedCap);
        $this->expectException(\LogicException::class);
        new RuleStrategyRegistry([$a, $b]);
    }

    private function stubStrategy(RuleType $type): RuleStrategy
    {
        return new class($type) implements RuleStrategy {
            public function __construct(private readonly RuleType $t) {}
            public function type(): RuleType { return $this->t; }
            public function validateParams(array $params): array { return $params; }
            public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void {}
            public function timeBoundaries(Rule $rule): iterable { return []; }
        };
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=RuleStrategyRegistryTest && cd ..
```

- [ ] **Step 3: Implement `RuleStrategyRegistry`**

`control-plane/app/Domain/Rule/RuleStrategyRegistry.php`:

```php
<?php

namespace App\Domain\Rule;

use App\Domain\Rule\Exceptions\UnknownRuleTypeException;

final class RuleStrategyRegistry
{
    /** @var array<string, RuleStrategy> indexed by RuleType::value */
    private array $byType = [];

    /** @param RuleStrategy[] $strategies */
    public function __construct(array $strategies)
    {
        foreach ($strategies as $s) {
            $key = $s->type()->value;
            if (isset($this->byType[$key])) {
                throw new \LogicException("Duplicate strategy registration for type: $key");
            }
            $this->byType[$key] = $s;
        }
    }

    public function for(RuleType $type): RuleStrategy
    {
        if (!isset($this->byType[$type->value])) {
            throw new UnknownRuleTypeException($type);
        }
        return $this->byType[$type->value];
    }

    /** @return RuleStrategy[] */
    public function all(): array
    {
        return array_values($this->byType);
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=RuleStrategyRegistryTest && cd ..
```

Expected: `OK (3 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Rule/RuleStrategyRegistry.php \
        control-plane/tests/Unit/Rule/RuleStrategyRegistryTest.php
git commit -m "feat(domain): add RuleStrategyRegistry (factory + duplicate guard)"
```

---

### Task 18: `FixedCapStrategy`

**Files:**
- Create: `control-plane/app/Domain/Rule/Strategies/FixedCapStrategy.php`
- Test: `control-plane/tests/Unit/Rule/Strategies/FixedCapStrategyTest.php`
- (Test helpers we'll reuse) `control-plane/tests/Unit/TestSupport/Make.php`

> §4.1: "Charger X is capped at N amperes." Claims target; amperes clamped to `min(requested, hardwareMax, remainingBudget)`. Subtracts from budget.

- [ ] **Step 1: Create a tiny test-only factory helper for entities (DRY across strategy tests)**

`control-plane/tests/Unit/TestSupport/Make.php`:

```php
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
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }
}
```

Add the namespace to `composer.json` dev autoload:

Edit `control-plane/composer.json` `autoload-dev.psr-4`:

```json
"autoload-dev": {
    "psr-4": {
        "Tests\\": "tests/",
        "App\\Tests\\Fakes\\": "tests/Unit/Fakes/",
        "Tests\\Unit\\TestSupport\\": "tests/Unit/TestSupport/"
    }
}
```

Then:

```bash
cd control-plane && composer dump-autoload && cd ..
```

- [ ] **Step 2: Write the failing test**

`control-plane/tests/Unit/Rule/Strategies/FixedCapStrategyTest.php`:

```php
<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\FixedCapStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class FixedCapStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::FixedCap, (new FixedCapStrategy())->type());
    }

    public function test_validates_params_requires_target_and_amperes(): void
    {
        $s = new FixedCapStrategy();
        $this->expectException(InvalidRuleParamsException::class);
        $s->validateParams([]);
    }

    public function test_claims_target_and_consumes_budget(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::FixedCap, priority: 800,
            params: ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertSame(180, $ctx->remainingBudget());
    }

    public function test_clamps_to_hardware_max(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, hwMax: 16);
        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 50]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(184, $ctx->remainingBudget());
    }

    public function test_clamps_to_remaining_budget(): void
    {
        $g    = Make::group(maxAmperes: 5);
        $a    = Make::charger($g->id, hwMax: 32);
        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(5, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_skips_when_target_already_claimed(): void
    {
        // §5.3: "if the target charger is not already claimed". First-claim-wins.
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 0, null, consumesBudget: false);  // pretend Exclude claimed first

        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);  // unchanged
        $this->assertSame(200, $ctx->remainingBudget());                    // unchanged
    }

    public function test_target_unknown_to_group_is_skipped(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 5]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        // unchanged
        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_no_time_boundaries(): void
    {
        $rule = Make::rule(Make::group(100)->id, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 1]);
        $this->assertSame([], iterator_to_array((function () use ($rule) {
            foreach ((new FixedCapStrategy())->timeBoundaries($rule) as $b) yield $b;
        })()));
    }
}
```

- [ ] **Step 3: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=FixedCapStrategyTest && cd ..
```

- [ ] **Step 4: Implement `FixedCapStrategy`**

`control-plane/app/Domain/Rule/Strategies/FixedCapStrategy.php`:

```php
<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;
use Ramsey\Uuid\Uuid;

final class FixedCapStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::FixedCap; }

    public function validateParams(array $params): array
    {
        $errors = [];
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            $errors['target_charger_id'] = 'must be a valid charger UUID';
        }
        if (!isset($params['amperes']) || !is_int($params['amperes']) || $params['amperes'] < 0) {
            $errors['amperes'] = 'must be a non-negative integer';
        }
        if ($errors) {
            throw new InvalidRuleParamsException('Invalid fixed_cap params', $errors);
        }
        return ['target_charger_id' => $params['target_charger_id'], 'amperes' => $params['amperes']];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;      // target not in group → skip
        if ($ctx->isClaimed($target)) return;                    // first-claim wins (§5.3)

        $charger   = $ctx->chargers[$target->uuid];
        $requested = (int) $rule->params['amperes'];
        $allocated = min($requested, $charger->hardwareMax->value, max(0, $ctx->remainingBudget()));

        $ctx->claim($target, $allocated, $rule->id, consumesBudget: true);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
```

- [ ] **Step 5: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=FixedCapStrategyTest && cd ..
```

Expected: `OK (7 tests, …)`.

- [ ] **Step 6: Commit**

```bash
git add control-plane/app/Domain/Rule/Strategies/FixedCapStrategy.php \
        control-plane/tests/Unit/Rule/Strategies/FixedCapStrategyTest.php \
        control-plane/tests/Unit/TestSupport/Make.php \
        control-plane/composer.json control-plane/composer.lock
git commit -m "feat(domain): add FixedCapStrategy + Make test helper"
```

---

### Task 19: `ReserveStrategy`

**Files:**
- Create: `control-plane/app/Domain/Rule/Strategies/ReserveStrategy.php`
- Test: `control-plane/tests/Unit/Rule/Strategies/ReserveStrategyTest.php`

> §4.4: Functionally identical to FixedCap; kept as a separate class for semantic auditability ("why does charger X always get 32A?" → "because of the reserve rule from partner Y"). We share the implementation via composition over inheritance — `ReserveStrategy` delegates to a `FixedCapStrategy` internally — to honor DRY without inheritance coupling.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/Strategies/ReserveStrategyTest.php`:

```php
<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ReserveStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ReserveStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::Reserve, (new ReserveStrategy())->type());
    }

    public function test_behaves_like_fixed_cap_for_budget(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::Reserve, 600,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 32]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new ReserveStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(168, $ctx->remainingBudget());
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
    }

    public function test_validates_params(): void
    {
        $this->expectException(InvalidRuleParamsException::class);
        (new ReserveStrategy())->validateParams([]);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ReserveStrategyTest && cd ..
```

- [ ] **Step 3: Implement `ReserveStrategy` (delegating to `FixedCapStrategy`)**

`control-plane/app/Domain/Rule/Strategies/ReserveStrategy.php`:

```php
<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;

final class ReserveStrategy implements RuleStrategy
{
    public function __construct(private readonly FixedCapStrategy $fixed = new FixedCapStrategy()) {}

    public function type(): RuleType { return RuleType::Reserve; }

    // §4.4: same params + claim semantics as fixed_cap; kept distinct for audit.
    public function validateParams(array $params): array
    {
        return $this->fixed->validateParams($params);
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $this->fixed->evaluate($rule, $ctx, $clock);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return $this->fixed->timeBoundaries($rule);
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ReserveStrategyTest && cd ..
```

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Rule/Strategies/ReserveStrategy.php \
        control-plane/tests/Unit/Rule/Strategies/ReserveStrategyTest.php
git commit -m "feat(domain): add ReserveStrategy (delegates to FixedCap for behavior)"
```

---

### Task 20: `ExcludeStrategy`

**Files:**
- Create: `control-plane/app/Domain/Rule/Strategies/ExcludeStrategy.php`
- Test: `control-plane/tests/Unit/Rule/Strategies/ExcludeStrategyTest.php`

> §4.3 + §S5: sets target to 0; **does not consume budget** — its share is freed for others.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/Strategies/ExcludeStrategyTest.php`:

```php
<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ExcludeStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ExcludeStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::Exclude, (new ExcludeStrategy())->type());
    }

    public function test_zeroes_target_and_does_not_consume_budget(): void
    {
        // §S5 — "Exclude does not consume budget"
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::Exclude, 950, ['target_charger_id' => $a->id->uuid]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new ExcludeStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertSame(200, $ctx->remainingBudget());
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
    }

    public function test_skips_when_target_already_claimed(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $rule = Make::rule($g->id, RuleType::Exclude, 950, ['target_charger_id' => $a->id->uuid]);
        (new ExcludeStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);  // unchanged
    }

    public function test_validates_params_requires_target(): void
    {
        $this->expectException(InvalidRuleParamsException::class);
        (new ExcludeStrategy())->validateParams([]);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ExcludeStrategyTest && cd ..
```

- [ ] **Step 3: Implement `ExcludeStrategy`**

`control-plane/app/Domain/Rule/Strategies/ExcludeStrategy.php`:

```php
<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;
use Ramsey\Uuid\Uuid;

final class ExcludeStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::Exclude; }

    public function validateParams(array $params): array
    {
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            throw new InvalidRuleParamsException('Invalid exclude params', [
                'target_charger_id' => 'must be a valid charger UUID',
            ]);
        }
        return ['target_charger_id' => $params['target_charger_id']];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;
        if ($ctx->isClaimed($target)) return;

        // §4.3: target → 0, budget unchanged.
        $ctx->claim($target, 0, $rule->id, consumesBudget: false);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ExcludeStrategyTest && cd ..
```

Expected: `OK (4 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Rule/Strategies/ExcludeStrategy.php \
        control-plane/tests/Unit/Rule/Strategies/ExcludeStrategyTest.php
git commit -m "feat(domain): add ExcludeStrategy (zero target, do not consume budget)"
```

---

### Task 21: `EvenSplitStrategy`

**Files:**
- Create: `control-plane/app/Domain/Rule/Strategies/EvenSplitStrategy.php`
- Test: `control-plane/tests/Unit/Rule/Strategies/EvenSplitStrategyTest.php`

> §4.2 + §5.3: claim every unclaimed charger; split remaining group budget evenly; clamp each share to hardware max; redistribute leftover **once** to still-uncapped chargers. Single redistribution pass — predictable, may leave slack on the table (spec calls this out as intentional).

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/Strategies/EvenSplitStrategyTest.php`:

```php
<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\EvenSplitStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class EvenSplitStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::EvenSplit, (new EvenSplitStrategy())->type());
    }

    public function test_no_params_validates_to_empty_array(): void
    {
        $this->assertSame([], (new EvenSplitStrategy())->validateParams([]));
        $this->assertSame([], (new EvenSplitStrategy())->validateParams(['ignored' => true]));
    }

    public function test_splits_budget_evenly_across_unclaimed(): void
    {
        $g  = Make::group(60);
        $a  = Make::charger($g->id, 32);
        $b  = Make::charger($g->id, 32);
        $c  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [
            $a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c,
        ]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // 60 / 3 = 20 each
        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(20, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(20, $ctx->result()->get($c->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_clamps_to_hardware_max_and_redistributes_once(): void
    {
        // §5.3: redistribute leftover from clamped chargers to uncapped ones, ONCE.
        $g  = Make::group(200);
        $a  = Make::charger($g->id, hwMax: 16);
        $b  = Make::charger($g->id, hwMax: 200);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // First pass: 100 each. a clamped to 16, slack = 84.
        // Redistribute: b uncapped → b = 100 + 84 = 184. Final budget remaining = 0.
        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(184, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_single_pass_may_leave_slack_with_chained_clamps(): void
    {
        // §5.3: "Single redistribution pass — predictable, may leave slack on the table".
        // a hw=16 (clamps both rounds), b hw=10 (clamps both rounds), c uncapped.
        $g  = Make::group(120);
        $a  = Make::charger($g->id, 16);
        $b  = Make::charger($g->id, 10);
        $c  = Make::charger($g->id, 200);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // Pass 1: 120/3 = 40 each. a clamped to 16 (slack 24), b clamped to 10 (slack 30).
        //   total slack = 54, c stays at 40 so far.
        // Pass 2 (single redistribution): 54 leftover into 1 uncapped charger (c).
        //   c = 40 + 54 = 94. a and b stay clamped; we DO NOT re-redistribute their slack.
        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(10, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(94, $ctx->result()->get($c->id)->amperes->value);
    }

    public function test_skips_chargers_already_claimed(): void
    {
        $g  = Make::group(60);
        $a  = Make::charger($g->id, 32);
        $b  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);  // 50 left after this

        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);
        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // Only b is unclaimed; gets the remaining 50 (clamped to 32 → 32, 18 slack lost).
        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);  // unchanged
        $this->assertSame(32, $ctx->result()->get($b->id)->amperes->value);
    }

    public function test_no_unclaimed_chargers_is_noop(): void
    {
        $g  = Make::group(100);
        $a  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);
        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(90, $ctx->remainingBudget());
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=EvenSplitStrategyTest && cd ..
```

- [ ] **Step 3: Implement `EvenSplitStrategy`**

`control-plane/app/Domain/Rule/Strategies/EvenSplitStrategy.php`:

```php
<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;

final class EvenSplitStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::EvenSplit; }

    public function validateParams(array $params): array
    {
        return [];   // §4.2: no params.
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $unclaimed = $ctx->unclaimedChargers();
        if (empty($unclaimed)) return;

        $budget = max(0, $ctx->remainingBudget());
        if ($budget === 0) {
            foreach ($unclaimed as $c) {
                $ctx->claim($c->id, 0, $rule->id, consumesBudget: false);
            }
            return;
        }

        // §5.3 pass 1: split evenly, clamp to hardware max.
        $share         = intdiv($budget, count($unclaimed));
        $firstPass     = [];     // chargerId.uuid => amperes
        $slack         = 0;
        $stillUncapped = [];     // chargerId.uuid => Charger (didn't clamp this pass)

        foreach ($unclaimed as $c) {
            $clamped = min($share, $c->hardwareMax->value);
            $firstPass[$c->id->uuid] = $clamped;
            if ($clamped < $share) {
                $slack += $share - $clamped;
            } else {
                $stillUncapped[$c->id->uuid] = $c;
            }
        }

        // §5.3 single redistribution pass — predictable, may leave slack on the table.
        if ($slack > 0 && !empty($stillUncapped)) {
            $extra = intdiv($slack, count($stillUncapped));
            foreach ($stillUncapped as $c) {
                $bonus = min($extra, $c->hardwareMax->value - $firstPass[$c->id->uuid]);
                $firstPass[$c->id->uuid] += $bonus;
            }
        }

        // Commit allocations + budget.
        $consumed = 0;
        foreach ($unclaimed as $c) {
            $amperes = $firstPass[$c->id->uuid];
            $ctx->claim($c->id, $amperes, $rule->id, consumesBudget: false);
            $consumed += $amperes;
        }
        $ctx->setRemainingBudget($ctx->remainingBudget() - $consumed);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
```

> **Why `consumesBudget: false` then manual `setRemainingBudget`?** EvenSplit needs to compute amperes for all chargers before deciding total budget consumption (because of the redistribution pass). Doing the budget bookkeeping in one shot keeps `claim()`'s precondition (no re-claim) intact while letting us debit the total at the end.

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=EvenSplitStrategyTest && cd ..
```

Expected: `OK (6 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Rule/Strategies/EvenSplitStrategy.php \
        control-plane/tests/Unit/Rule/Strategies/EvenSplitStrategyTest.php
git commit -m "feat(domain): add EvenSplitStrategy with single-pass redistribution"
```

---

### Task 22: `ScheduledCapStrategy`

**Files:**
- Create: `control-plane/app/Domain/Rule/Strategies/ScheduledCapStrategy.php`
- Test: `control-plane/tests/Unit/Rule/Strategies/ScheduledCapStrategyTest.php`

> §4.5: behaves like a fixed cap during an active period; no-op otherwise. Params shape: `{ target_charger_id, periods: [{ from: ISO8601, to: ISO8601, amperes: int }, ...] }`. `timeBoundaries()` yields every `from` and `to` so the scheduler (Plan 4) can wake the resolver at the right moments.

- [ ] **Step 1: Write the failing test**

`control-plane/tests/Unit/Rule/Strategies/ScheduledCapStrategyTest.php`:

```php
<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ScheduledCapStrategy;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ScheduledCapStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::ScheduledCap, (new ScheduledCapStrategy())->type());
    }

    public function test_validates_params(): void
    {
        $s = new ScheduledCapStrategy();
        $this->expectException(InvalidRuleParamsException::class);
        $s->validateParams(['target_charger_id' => 'not-a-uuid', 'periods' => []]);
    }

    public function test_active_period_caps_target(): void
    {
        $g     = Make::group(200);
        $a     = Make::charger($g->id, 32);
        $rule  = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [[
                'from'    => '2026-05-11T10:00:00+00:00',
                'to'      => '2026-05-11T12:00:00+00:00',
                'amperes' => 5,
            ]],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $clock = new FakeClock('2026-05-11T11:00:00+00:00');

        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clock);

        $this->assertSame(5, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(195, $ctx->remainingBudget());
    }

    public function test_outside_any_period_is_noop(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [[
                'from' => '2026-05-11T10:00:00+00:00',
                'to'   => '2026-05-11T12:00:00+00:00',
                'amperes' => 5,
            ]],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $clock = new FakeClock('2026-05-11T13:00:00+00:00');

        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clock);

        // No claim — charger keeps default (hardware max), priority did NOT consume.
        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertFalse($ctx->isClaimed($a->id));
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_finds_period_among_many(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [
                ['from' => '2026-05-11T08:00:00+00:00', 'to' => '2026-05-11T10:00:00+00:00', 'amperes' => 3],
                ['from' => '2026-05-11T14:00:00+00:00', 'to' => '2026-05-11T16:00:00+00:00', 'amperes' => 7],
            ],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);

        $clockIn  = new FakeClock('2026-05-11T15:00:00+00:00');
        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clockIn);
        $this->assertSame(7, $ctx->result()->get($a->id)->amperes->value);
    }

    public function test_time_boundaries_yields_every_from_and_to(): void
    {
        $rule = Make::rule(Make::group(100)->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid,
            'periods' => [
                ['from' => '2026-05-11T08:00:00+00:00', 'to' => '2026-05-11T10:00:00+00:00', 'amperes' => 3],
                ['from' => '2026-05-11T14:00:00+00:00', 'to' => '2026-05-11T16:00:00+00:00', 'amperes' => 7],
            ],
        ]);
        $boundaries = iterator_to_array((new ScheduledCapStrategy())->timeBoundaries($rule));
        $this->assertCount(4, $boundaries);
        $this->assertEquals(CarbonImmutable::parse('2026-05-11T08:00:00+00:00'), $boundaries[0]);
        $this->assertEquals(CarbonImmutable::parse('2026-05-11T16:00:00+00:00'), end($boundaries));
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ScheduledCapStrategyTest && cd ..
```

- [ ] **Step 3: Implement `ScheduledCapStrategy`**

`control-plane/app/Domain/Rule/Strategies/ScheduledCapStrategy.php`:

```php
<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

final class ScheduledCapStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::ScheduledCap; }

    public function validateParams(array $params): array
    {
        $errors = [];
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            $errors['target_charger_id'] = 'must be a valid charger UUID';
        }
        if (!isset($params['periods']) || !is_array($params['periods']) || empty($params['periods'])) {
            $errors['periods'] = 'must be a non-empty array of {from, to, amperes}';
        } else {
            foreach ($params['periods'] as $i => $p) {
                if (!is_array($p) || !isset($p['from'], $p['to'], $p['amperes'])) {
                    $errors["periods.$i"] = 'must have from, to, amperes';
                    continue;
                }
                $from = CarbonImmutable::createFromFormat(\DateTimeInterface::ATOM, $p['from']) ?: null;
                $to   = CarbonImmutable::createFromFormat(\DateTimeInterface::ATOM, $p['to'])   ?: null;
                if (!$from)               $errors["periods.$i.from"] = 'must be ISO 8601 (RFC3339) timestamp';
                if (!$to)                 $errors["periods.$i.to"]   = 'must be ISO 8601 (RFC3339) timestamp';
                if ($from && $to && $from >= $to) $errors["periods.$i"] = 'from must be strictly before to';
                if (!is_int($p['amperes']) || $p['amperes'] < 0) $errors["periods.$i.amperes"] = 'must be non-negative integer';
            }
        }
        if ($errors) throw new InvalidRuleParamsException('Invalid scheduled_cap params', $errors);

        // Normalize: sort periods by 'from'.
        $periods = $params['periods'];
        usort($periods, fn($a, $b) => strcmp($a['from'], $b['from']));
        return [
            'target_charger_id' => $params['target_charger_id'],
            'periods' => $periods,
        ];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;
        if ($ctx->isClaimed($target)) return;

        $now = $clock->now();
        $active = $this->findActivePeriod($rule->params['periods'], $now);
        if ($active === null) return;        // §4.5: outside any period → contribute nothing

        $charger   = $ctx->chargers[$target->uuid];
        $requested = (int) $active['amperes'];
        $allocated = min($requested, $charger->hardwareMax->value, max(0, $ctx->remainingBudget()));
        $ctx->claim($target, $allocated, $rule->id, consumesBudget: true);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        foreach ($rule->params['periods'] as $p) {
            yield CarbonImmutable::parse($p['from']);
            yield CarbonImmutable::parse($p['to']);
        }
    }

    /** @param array<int, array{from:string,to:string,amperes:int}> $periods */
    private function findActivePeriod(array $periods, CarbonImmutable $now): ?array
    {
        foreach ($periods as $p) {
            $from = CarbonImmutable::parse($p['from']);
            $to   = CarbonImmutable::parse($p['to']);
            if ($now >= $from && $now < $to) return $p;
        }
        return null;
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ScheduledCapStrategyTest && cd ..
```

Expected: `OK (5 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Rule/Strategies/ScheduledCapStrategy.php \
        control-plane/tests/Unit/Rule/Strategies/ScheduledCapStrategyTest.php
git commit -m "feat(domain): add ScheduledCapStrategy with active-period evaluation"
```

---

# Phase G — Eligibility (Specification pattern)

> §5.2: rules whose `status != active`, `superseded_at` set, or current time outside `[effective_from, effective_until]` are invisible to the resolver. We model each predicate as a `RuleSpecification` and compose them in `EligibilityFilter`.

### Task 23: `RuleSpecification` interface + 3 specs

**Files:**
- Create: `control-plane/app/Domain/Resolver/RuleSpecification.php`
- Create: `control-plane/app/Domain/Resolver/Specifications/NotPaused.php`
- Create: `control-plane/app/Domain/Resolver/Specifications/NotSuperseded.php`
- Create: `control-plane/app/Domain/Resolver/Specifications/WithinEffectiveWindow.php`
- Test: `control-plane/tests/Unit/Resolver/EligibilityFilterTest.php` (covers all four together)

- [ ] **Step 1: Write the failing test (covering all three specs + the filter composing them — written now so we TDD specs + filter in one slice)**

`control-plane/tests/Unit/Resolver/EligibilityFilterTest.php`:

```php
<?php

namespace Tests\Unit\Resolver;

use App\Domain\Resolver\EligibilityFilter;
use App\Domain\Resolver\Specifications\NotPaused;
use App\Domain\Resolver\Specifications\NotSuperseded;
use App\Domain\Resolver\Specifications\WithinEffectiveWindow;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class EligibilityFilterTest extends TestCase
{
    private function makeFilter(): EligibilityFilter
    {
        return new EligibilityFilter([new NotPaused(), new NotSuperseded(), new WithinEffectiveWindow()]);
    }

    public function test_active_in_window_passes(): void
    {
        $gid   = \App\Domain\Common\GroupId::generate();
        $rule  = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10]);
        $filter = $this->makeFilter();

        $this->assertSame([$rule], $filter->filter([$rule], new FakeClock()));
    }

    public function test_paused_rule_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            status: RuleStatus::Paused);

        $this->assertSame([], $this->makeFilter()->filter([$rule], new FakeClock()));
    }

    public function test_superseded_rule_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $now = CarbonImmutable::now();
        // Construct directly to set supersededAt
        $rule = new Rule(
            id: \App\Domain\Common\RuleId::generate(),
            groupId: $gid,
            source: 's',
            type: RuleType::FixedCap,
            priority: 800,
            status: RuleStatus::Active,
            params: ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null,
            supersededAt: $now,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );

        $this->assertSame([], $this->makeFilter()->filter([$rule], new FakeClock()));
    }

    public function test_before_effective_from_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: CarbonImmutable::parse('2026-05-11T15:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T14:00:00+00:00');
        $this->assertSame([], $this->makeFilter()->filter([$rule], $clock));
    }

    public function test_after_effective_until_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveUntil: CarbonImmutable::parse('2026-05-11T11:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T12:00:00+00:00');
        $this->assertSame([], $this->makeFilter()->filter([$rule], $clock));
    }

    public function test_within_effective_window_passes(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: CarbonImmutable::parse('2026-05-11T10:00:00+00:00'),
            effectiveUntil: CarbonImmutable::parse('2026-05-11T20:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T15:00:00+00:00');
        $this->assertSame([$rule], $this->makeFilter()->filter([$rule], $clock));
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=EligibilityFilterTest && cd ..
```

- [ ] **Step 3: Implement `RuleSpecification` interface**

`control-plane/app/Domain/Resolver/RuleSpecification.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Clock;
use App\Domain\Rule\Rule;

interface RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool;
}
```

- [ ] **Step 4: Implement `NotPaused`**

`control-plane/app/Domain/Resolver/Specifications/NotPaused.php`:

```php
<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;

final class NotPaused implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        return $rule->status === RuleStatus::Active;
    }
}
```

- [ ] **Step 5: Implement `NotSuperseded`**

`control-plane/app/Domain/Resolver/Specifications/NotSuperseded.php`:

```php
<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;

final class NotSuperseded implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        return $rule->supersededAt === null;
    }
}
```

- [ ] **Step 6: Implement `WithinEffectiveWindow`**

`control-plane/app/Domain/Resolver/Specifications/WithinEffectiveWindow.php`:

```php
<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;

final class WithinEffectiveWindow implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        $now = $clock->now();
        if ($rule->effectiveFrom !== null && $now < $rule->effectiveFrom) return false;
        if ($rule->effectiveUntil !== null && $now >= $rule->effectiveUntil) return false;
        return true;
    }
}
```

- [ ] **Step 7: Implement `EligibilityFilter`**

`control-plane/app/Domain/Resolver/EligibilityFilter.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Clock;
use App\Domain\Rule\Rule;

final class EligibilityFilter
{
    /** @param RuleSpecification[] $specs */
    public function __construct(private readonly array $specs) {}

    /**
     * @param iterable<Rule> $rules
     * @return Rule[]
     */
    public function filter(iterable $rules, Clock $clock): array
    {
        $out = [];
        foreach ($rules as $rule) {
            foreach ($this->specs as $spec) {
                if (!$spec->isSatisfiedBy($rule, $clock)) continue 2;
            }
            $out[] = $rule;
        }
        return $out;
    }
}
```

- [ ] **Step 8: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=EligibilityFilterTest && cd ..
```

Expected: `OK (6 tests, …)`.

- [ ] **Step 9: Commit**

```bash
git add control-plane/app/Domain/Resolver/RuleSpecification.php \
        control-plane/app/Domain/Resolver/Specifications/ \
        control-plane/app/Domain/Resolver/EligibilityFilter.php \
        control-plane/tests/Unit/Resolver/EligibilityFilterTest.php
git commit -m "feat(domain): add EligibilityFilter and three RuleSpecifications"
```

---

# Phase H — Resolver (the Chain-of-Responsibility driver)

### Task 24: In-memory repository fakes

**Files:**
- Create: `control-plane/tests/Unit/Fakes/InMemoryGroupRepository.php`
- Create: `control-plane/tests/Unit/Fakes/InMemoryChargerRepository.php`
- Create: `control-plane/tests/Unit/Fakes/InMemoryRuleRepository.php`

> The resolver needs `GroupRepository`, `ChargerRepository`, `RuleRepository`. We implement minimal in-memory fakes for unit tests. They live in `App\Tests\Fakes` namespace (already wired via `composer.json`).

- [ ] **Step 1: Implement `InMemoryGroupRepository`**

`control-plane/tests/Unit/Fakes/InMemoryGroupRepository.php`:

```php
<?php

namespace App\Tests\Fakes;

use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Group\GroupRepository;

final class InMemoryGroupRepository implements GroupRepository
{
    /** @var array<string, Group> */
    private array $byId = [];

    public function get(GroupId $id): Group
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new GroupNotFoundException("Group not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function save(Group $g): void { $this->byId[$g->id->uuid] = $g; }

    public function delete(GroupId $id): void { unset($this->byId[$id->uuid]); }
}
```

- [ ] **Step 2: Implement `InMemoryChargerRepository`**

`control-plane/tests/Unit/Fakes/InMemoryChargerRepository.php`:

```php
<?php

namespace App\Tests\Fakes;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;

final class InMemoryChargerRepository implements ChargerRepository
{
    /** @var array<string, Charger> chargerId.uuid => Charger */
    private array $byId = [];

    public function byId(ChargerId $id): Charger
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new ChargerNotFoundException("Charger not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function forGroup(GroupId $groupId): array
    {
        $out = [];
        foreach ($this->byId as $c) {
            if ($c->groupId->equals($groupId)) $out[$c->id->uuid] = $c;
        }
        return $out;
    }

    public function save(Charger $c): void { $this->byId[$c->id->uuid] = $c; }
}
```

- [ ] **Step 3: Implement `InMemoryRuleRepository`**

`control-plane/tests/Unit/Fakes/InMemoryRuleRepository.php`:

```php
<?php

namespace App\Tests\Fakes;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\SupersedeResult;
use Carbon\CarbonImmutable;

final class InMemoryRuleRepository implements RuleRepository
{
    /** @var array<string, Rule> ruleId.uuid => Rule */
    private array $byId = [];

    public function activeForGroup(GroupId $g): array
    {
        $rules = array_values(array_filter(
            $this->byId,
            fn(Rule $r) => $r->groupId->equals($g) && $r->supersededAt === null,
        ));
        // §5.3 step 2: DESC priority, DESC created_at.
        usort($rules, function (Rule $a, Rule $b) {
            return $b->priority <=> $a->priority
                ?: $b->createdAt <=> $a->createdAt;
        });
        return $rules;
    }

    public function byId(RuleId $id): Rule
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new RuleNotFoundException("Rule not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function supersedeAndInsert(Rule $new): SupersedeResult
    {
        $count = 0;
        foreach ($this->byId as $id => $r) {
            if ($r->groupId->equals($new->groupId) && $r->source === $new->source && $r->supersededAt === null) {
                $this->byId[$id] = new Rule(
                    id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
                    priority: $r->priority, status: $r->status, params: $r->params,
                    effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
                    supersededAt: $new->createdAt,
                    pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
                    createdAt: $r->createdAt, updatedAt: $r->createdAt,
                );
                $count++;
            }
        }
        $this->byId[$new->id->uuid] = $new;
        return new SupersedeResult($count);
    }

    public function update(Rule $rule): void { $this->byId[$rule->id->uuid] = $rule; }

    public function setStatus(RuleId $id, RuleStatus $status, ?string $by, ?string $reason, ?CarbonImmutable $until, CarbonImmutable $now): void
    {
        $r = $this->byId($id);
        $this->byId[$id->uuid] = new Rule(
            id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
            priority: $r->priority, status: $status, params: $r->params,
            effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
            supersededAt: $r->supersededAt,
            pausedBy: $by, pauseReason: $reason, pausedUntil: $until,
            createdAt: $r->createdAt, updatedAt: $now,
        );
    }

    public function softDelete(RuleId $id, CarbonImmutable $now): void
    {
        $r = $this->byId($id);
        $this->byId[$id->uuid] = new Rule(
            id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
            priority: $r->priority, status: $r->status, params: $r->params,
            effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
            supersededAt: $now,
            pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
            createdAt: $r->createdAt, updatedAt: $now,
        );
    }
}
```

- [ ] **Step 4: Commit (exercised by next task)**

```bash
git add control-plane/tests/Unit/Fakes/
git commit -m "test(fakes): add in-memory Group/Charger/Rule repositories"
```

---

### Task 25: `Resolver` + the §5.4 Worked Example

**Files:**
- Create: `control-plane/app/Domain/Resolver/Resolver.php`
- Test: `control-plane/tests/Unit/Resolver/ResolverTest.php`

> This is the single highest-value test in Plan 1. If `ResolverTest::test_worked_example_section_5_4_reproduces_expected_result` passes, the resolution algorithm is correct against the canonical spec example.

- [ ] **Step 1: Write the failing test (full coverage: worked example + 5 edge cases)**

`control-plane/tests/Unit/Resolver/ResolverTest.php`:

```php
<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Resolver\EligibilityFilter;
use App\Domain\Resolver\Resolver;
use App\Domain\Resolver\Specifications\NotPaused;
use App\Domain\Resolver\Specifications\NotSuperseded;
use App\Domain\Resolver\Specifications\WithinEffectiveWindow;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\EvenSplitStrategy;
use App\Domain\Rule\Strategies\ExcludeStrategy;
use App\Domain\Rule\Strategies\FixedCapStrategy;
use App\Domain\Rule\Strategies\ReserveStrategy;
use App\Domain\Rule\Strategies\ScheduledCapStrategy;
use App\Tests\Fakes\InMemoryChargerRepository;
use App\Tests\Fakes\InMemoryGroupRepository;
use App\Tests\Fakes\InMemoryRuleRepository;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ResolverTest extends TestCase
{
    private InMemoryGroupRepository $groups;
    private InMemoryChargerRepository $chargers;
    private InMemoryRuleRepository $rules;
    private Resolver $resolver;
    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->groups   = new InMemoryGroupRepository();
        $this->chargers = new InMemoryChargerRepository();
        $this->rules    = new InMemoryRuleRepository();
        $this->clock    = new FakeClock();

        $registry = new RuleStrategyRegistry([
            new FixedCapStrategy(), new EvenSplitStrategy(),
            new ExcludeStrategy(),  new ReserveStrategy(), new ScheduledCapStrategy(),
        ]);
        $filter = new EligibilityFilter([new NotPaused(), new NotSuperseded(), new WithinEffectiveWindow()]);
        $this->resolver = new Resolver($this->rules, $this->chargers, $this->groups, $filter, $registry, $this->clock);
    }

    public function test_worked_example_section_5_4_reproduces_expected_result(): void
    {
        // §5.4: budget 200A, 3 chargers (32A hwmax each).
        // R1 fixedCap A=0 priority 950 (safety)
        // R2 fixedCap B=20 priority 800 (override)
        // R3 fixedCap A=32 priority 600 (partner — should LOSE due to first-claim-wins)
        // R4 evenSplit  priority 0
        // Expected: A=0 (R1), B=20 (R2), C=32 (R4). Unused budget 148.

        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(200), CarbonImmutable::now()));

        $a = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $b = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $c = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $this->chargers->save($a);
        $this->chargers->save($b);
        $this->chargers->save($c);

        $t0 = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');

        $r1 = Make::rule($gid, RuleType::FixedCap, 950,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 0], source: 'safety', now: $t0);
        $r2 = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => $b->id->uuid, 'amperes' => 20], source: 'override', now: $t0->addSecond());
        $r3 = Make::rule($gid, RuleType::FixedCap, 600,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 32], source: 'partner', now: $t0->addSeconds(2));
        $r4 = Make::rule($gid, RuleType::EvenSplit, 0, [], source: 'fallback', now: $t0->addSeconds(3));

        $this->rules->supersedeAndInsert($r1);
        $this->rules->supersedeAndInsert($r2);
        $this->rules->supersedeAndInsert($r3);
        $this->rules->supersedeAndInsert($r4);

        $result = $this->resolver->resolve($gid);

        $this->assertSame(0,  $result->get($a->id)->amperes->value);
        $this->assertSame(20, $result->get($b->id)->amperes->value);
        $this->assertSame(32, $result->get($c->id)->amperes->value);

        $this->assertTrue($result->get($a->id)->sourceRuleId?->equals($r1->id),
            'A must be attributed to safety rule R1');
        $this->assertTrue($result->get($b->id)->sourceRuleId?->equals($r2->id),
            'B must be attributed to override rule R2');
        $this->assertTrue($result->get($c->id)->sourceRuleId?->equals($r4->id),
            'C must be attributed to even-split fallback R4');
    }

    public function test_empty_group_yields_no_allocations(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $this->assertSame([], $this->resolver->resolve($gid)->all());
    }

    public function test_no_rules_means_every_charger_at_hardware_max(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 16);
        $b = Make::charger($gid, 20);
        $this->chargers->save($a);
        $this->chargers->save($b);

        $result = $this->resolver->resolve($gid);
        $this->assertSame(16, $result->get($a->id)->amperes->value);
        $this->assertSame(20, $result->get($b->id)->amperes->value);
        $this->assertNull($result->get($a->id)->sourceRuleId);
    }

    public function test_tied_priorities_newest_first(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 32);
        $this->chargers->save($a);

        $t0 = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');
        $older = Make::rule($gid, RuleType::FixedCap, 500,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 10], source: 'p1', now: $t0);
        $newer = Make::rule($gid, RuleType::FixedCap, 500,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 25], source: 'p2', now: $t0->addSeconds(10));

        $this->rules->supersedeAndInsert($older);
        $this->rules->supersedeAndInsert($newer);

        $result = $this->resolver->resolve($gid);
        $this->assertSame(25, $result->get($a->id)->amperes->value,
            'Tied priority — newer rule wins per §5.3');
    }

    public function test_paused_rule_does_not_apply(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 32);
        $this->chargers->save($a);

        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 5],
            status: \App\Domain\Rule\RuleStatus::Paused);
        $this->rules->supersedeAndInsert($rule);

        $this->assertSame(32, $this->resolver->resolve($gid)->get($a->id)->amperes->value);
    }
}
```

- [ ] **Step 2: Run and verify failure**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ResolverTest && cd ..
```

Expected: class-not-found for `Resolver`.

- [ ] **Step 3: Implement `Resolver`**

`control-plane/app/Domain/Resolver/Resolver.php`:

```php
<?php

namespace App\Domain\Resolver;

use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;

/**
 * Chain-of-Responsibility driver over RuleStrategy implementations.
 * For each group: collect active eligible rules in priority order, then let
 * each strategy mutate a shared ResolutionContext. First-claim-wins per §5.3.
 *
 * The output (DesiredStateMap) is a pure value — no I/O. Persistence and
 * work-queue signaling are the Application layer's job (`ResolveGroupAction`).
 */
final class Resolver
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChargerRepository $chargers,
        private readonly GroupRepository $groups,
        private readonly EligibilityFilter $filter,
        private readonly RuleStrategyRegistry $strategies,
        private readonly Clock $clock,
    ) {}

    public function resolve(GroupId $groupId): DesiredStateMap
    {
        $group    = $this->groups->get($groupId);
        $chargers = $this->chargers->forGroup($groupId);
        $rules    = $this->rules->activeForGroup($groupId);
        $eligible = $this->filter->filter($rules, $this->clock);

        $ctx = new ResolutionContext($group, $chargers);
        foreach ($eligible as $rule) {
            $this->strategies->for($rule->type)->evaluate($rule, $ctx, $this->clock);
        }
        return $ctx->result();
    }
}
```

- [ ] **Step 4: Run and verify pass**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit --filter=ResolverTest && cd ..
```

Expected: `OK (5 tests, …)`.

- [ ] **Step 5: Commit**

```bash
git add control-plane/app/Domain/Resolver/Resolver.php \
        control-plane/tests/Unit/Resolver/ResolverTest.php
git commit -m "feat(domain): add Resolver (Chain-of-Responsibility driver over strategies)"
```

---

# Phase I — State repository interfaces (for later plans)

> These interfaces are needed by Plan 2 (Eloquent impls) and Plan 3 (ResolveGroupAction, ChargerTick). We define them here so the Domain folder is *complete* by the end of Plan 1 — no later plan needs to add a domain interface.

### Task 26: All remaining state repository interfaces

**Files:**
- Create: `control-plane/app/Domain/State/DesiredStateRow.php`
- Create: `control-plane/app/Domain/State/DesiredStateRepository.php`
- Create: `control-plane/app/Domain/State/AppliedStateRow.php`
- Create: `control-plane/app/Domain/State/AppliedStateRepository.php`
- Create: `control-plane/app/Domain/State/OutboxRepository.php`
- Create: `control-plane/app/Domain/State/ScheduledReconcileRepository.php`
- Create: `control-plane/app/Domain/State/WorkQueueRepository.php`
- Create: `control-plane/app/Domain/State/AuditEvent.php`
- Create: `control-plane/app/Domain/State/AuditWriter.php`

- [ ] **Step 1: Implement state rows + interfaces**

`control-plane/app/Domain/State/DesiredStateRow.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class DesiredStateRow
{
    public function __construct(
        public ChargerId $chargerId,
        public Amperes $amperes,
        public ?RuleId $sourceRuleId,
        public CarbonImmutable $updatedAt,
    ) {}
}
```

`control-plane/app/Domain/State/DesiredStateRepository.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateMap;

interface DesiredStateRepository
{
    public function forCharger(ChargerId $id): ?DesiredStateRow;

    /** @return array<string, DesiredStateRow> keyed by ChargerId::uuid */
    public function forGroup(GroupId $g): array;

    /** Overwrite desired_state rows for every charger in the map. */
    public function writeAll(GroupId $g, DesiredStateMap $map): void;
}
```

`control-plane/app/Domain/State/AppliedStateRow.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use Carbon\CarbonImmutable;

final readonly class AppliedStateRow
{
    public function __construct(
        public ChargerId $chargerId,
        public ?int $amperes,
        public ?CarbonImmutable $appliedAt,
        public int $retryCount,
        public ?string $lastError,
        public bool $dirty,
        public ?CarbonImmutable $nextAttemptAt,
    ) {}

    public function matches(DesiredStateRow $desired): bool
    {
        return $this->amperes !== null
            && $this->amperes === $desired->amperes->value;
    }
}
```

`control-plane/app/Domain/State/AppliedStateRepository.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use Carbon\CarbonImmutable;

interface AppliedStateRepository
{
    public function forCharger(ChargerId $id): AppliedStateRow;        // returns synthetic "never applied" row if absent

    public function markApplied(ChargerId $id, int $amperes, CarbonImmutable $when): void;

    public function markFailed(ChargerId $id, string $error, CarbonImmutable $when): void;
}
```

`control-plane/app/Domain/State/OutboxRepository.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\GroupId;

interface OutboxRepository
{
    /**
     * Append an event to the outbox. MUST be called inside the same DB
     * transaction as the rule write that motivated it (§7.2 invariant).
     */
    public function publish(string $type, GroupId $groupId, array $payload): void;
}
```

`control-plane/app/Domain/State/ScheduledReconcileRepository.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

interface ScheduledReconcileRepository
{
    public function schedule(GroupId $g, CarbonImmutable $fireAt, string $reason, ?RuleId $sourceRuleId): void;

    /** Remove all not-yet-fired wake-ups tied to a given rule (used on rule update / supersede). */
    public function cancelForRule(RuleId $id): void;
}
```

`control-plane/app/Domain/State/WorkQueueRepository.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;

interface WorkQueueRepository
{
    /**
     * §7.3 contract: a key (chargerId) is in the queue at most once.
     *  - absent      → insert
     *  - present, unclaimed → no-op
     *  - present, claimed   → set dirty=true (worker re-enqueues on completion)
     */
    public function enqueueOrMarkDirty(ChargerId $id): void;

    /** Re-enqueue with a backoff window (sets next_attempt_at). */
    public function requeueWithDelay(ChargerId $id, int $delayMs): void;
}
```

`control-plane/app/Domain/State/AuditEvent.php`:

```php
<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

final readonly class AuditEvent
{
    public function __construct(
        public string $type,
        public ?ChargerId $chargerId,
        public ?GroupId $groupId,
        public ?RuleId $ruleId,
        public array $payload,
        public CarbonImmutable $occurredAt,
    ) {}
}
```

`control-plane/app/Domain/State/AuditWriter.php`:

```php
<?php

namespace App\Domain\State;

interface AuditWriter
{
    /**
     * Non-blocking record (§10.2). MUST NOT do I/O on the hot path —
     * implementations buffer in-process and flush asynchronously.
     */
    public function record(AuditEvent $event): void;
}
```

- [ ] **Step 2: Commit (interfaces only — implementations in Plan 2/3)**

```bash
git add control-plane/app/Domain/State/
git commit -m "feat(domain): add state repository interfaces (desired/applied/outbox/queue/audit)"
```

---

# Phase J — Closeout

### Task 27: Full Unit suite + sanity-check

**Files:** none new. This task verifies everything together.

- [ ] **Step 1: Run the complete Unit suite**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Unit && cd ..
```

Expected: every test passes. The count should be in the vicinity of 40+ tests across ~10 files. No failures, no warnings, no risky tests.

- [ ] **Step 2: Run a strict static check (no PHP errors anywhere in `app/Domain`)**

```bash
cd control-plane && find app/Domain -name '*.php' -print0 | xargs -0 -I{} php -l {} && cd ..
```

Expected: every line reads `No syntax errors detected in …`.

- [ ] **Step 3: Migration smoke test (full schema applies cleanly)**

```bash
make up
cd control-plane && php artisan migrate:fresh --force && cd ..
```

Expected: every migration runs without error.

- [ ] **Step 4: Document Plan 1 completion in the README**

Append to `README.md`:

```markdown
## Plan status

- ✅ Plan 1 — Foundation & Domain Core (this commit)
- ⏳ Plan 2 — Persistence, Actions & REST API
- ⏳ Plan 3 — Resolution Pipeline & Mock Gateway
- ⏳ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ⏳ Plan 5 — Horizontal Sharding
```

- [ ] **Step 5: Final commit**

```bash
git add README.md
git commit -m "docs: mark Plan 1 (Foundation & Domain Core) complete"
```

- [ ] **Step 6: Confirm tag**

```bash
git tag plan-1-complete
git log --oneline | head -30
```

Expected: ~25–30 small commits since `init`, each green at the time. Tag `plan-1-complete` points at HEAD.

---

# Self-review (executed by plan author)

**1. Spec coverage:**

- §2 glossary — all entity names match: ✔
- §3 domain — Group, Charger, Rule, DesiredState (row), AppliedState (row), Scheduled reconcile (table), Audit (table + event), all interfaces/entities present: ✔
- §4 rule types — 5 strategies + enum, no more no less: ✔
- §5 resolution — Resolver + ResolutionContext + EligibilityFilter + specs, §5.4 Worked Example is a passing test: ✔
- §5.4 — Verified line by line against ResolverTest::test_worked_example_section_5_4_reproduces_expected_result: ✔
- §6.1 partial unique index — created in migration 3: ✔
- §6.6 — `timeBoundaries()` on strategies + `ScheduledReconcileRepository` interface created (implementation deferred to Plan 4 per scope): ✔ (deferred deliberately)
- §14 invariant 1 — DB index exists; supersede-and-insert contract documented on `RuleRepository`: ✔ (impl in Plan 2)
- §14 invariants 4–7 — explicitly deferred to Plan 3+: ✔ (deferred deliberately)

**2. Placeholders:** none — every code block is complete. No "TBD", "implement later", or vague test-stub language.

**3. Type consistency:** spot-checked names that appear across tasks:
- `RuleStrategy::evaluate(Rule, ResolutionContext, Clock): void` — same in Task 16 (interface), 18/19/20/21/22 (impls), 25 (resolver caller): ✔
- `ResolutionContext::claim(ChargerId, int, ?RuleId, bool $consumesBudget): void` — same everywhere: ✔
- `DesiredStateMap::get(ChargerId): Allocation` — same in Task 14 + 15 + 25: ✔
- `RuleRepository::supersedeAndInsert(Rule): SupersedeResult` — interface defined in Task 13, used in Fakes Task 24: ✔
- `Clock::now(): CarbonImmutable` — same everywhere: ✔

**4. Scope:** Plan 1 produces a working, testable artifact (Unit suite green) without touching infrastructure. Plans 2–5 build on this without modifying Domain code. ✔

---

## Notes for the implementing engineer

- **Why no Eloquent in Plan 1**: every Domain class can be unit-tested at <1ms each because nothing touches the DB. This is the SOLID payoff. Plan 2 adds Eloquent repositories behind the same interfaces.
- **Why ReserveStrategy delegates to FixedCapStrategy**: DRY. Two classes for semantic clarity (audit) but one implementation. If they ever diverge, the abstraction is already there.
- **Why ResolutionContext is mutable**: the Chain-of-Responsibility hands the same context to each strategy in sequence. Each strategy reads then mutates. Immutability would force allocating a new context on every claim — wasteful, and the mutation is bounded to a single in-memory pass.
- **Why time boundaries belong on the strategy**: a new rule type that has time-based behavior just implements `timeBoundaries()` — no resolver or scheduler change. The Scheduler (Plan 4) iterates `RuleStrategyRegistry::all()` and asks each strategy for its boundaries on rule write.
- **What I deliberately did NOT do**: no DI container wiring in Plan 1 (those bindings go in Plan 2's `DomainServiceProvider` since they only matter when Eloquent + actions exist). No HTTP, no daemons, no docker for the app. Keeping Plan 1 focused on the algorithm.
