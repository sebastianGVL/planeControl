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

## End-to-end

```bash
make up               # postgres + mock-ocpp-gateway
make test-acceptance  # runs S1–S10 against the running stack
```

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

## Web UI (testing)

A Blade-based UI lives at `http://localhost:8000` (after `cd control-plane && php artisan serve`):

- `/`             — dashboard with system stats, auto-refreshes every 2 s
- `/groups`       — list / create groups
- `/groups/{id}`  — see chargers (with drift colour code), active rules, lifecycle actions
- `/groups/{id}/rules/new` — pick a rule type and create one
- `/rules/{id}`   — view rule, edit, pause/resume/soft-delete
- `/audit`        — latest 200 audit events (apply attempts)
- `/system`       — raw outbox + work queue + scheduled reconciles + shard leases tables
- `/gateway`      — view mock-gateway call log, reset state, inject failures (§S9 interactive)

The navbar's "▶ Pump all daemons" button runs all four daemons (scheduler → outbox → reconciler → audit) synchronously — handy for stepping through the hot path.

### Manual smoke check

1. Open `http://localhost:8000` — dashboard renders.
2. Groups → create "Demo", 200 A.
3. Add charger "C1" (external_id `OCPP-DEMO-1`, HW max 32).
4. Add rule → Fixed cap → priority 800, target C1, amperes 10.
5. Click "Pump all daemons". The group page should show C1 with a green drift dot and applied=10.
6. Gateway page should show one call to `OCPP-DEMO-1` at 10 A.

## Layout

- `control-plane/` — main Laravel app
- `mock-ocpp-gateway/` — simulated OCPP gateway (added in Plan 3)

## Plan status

- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway
- ✅ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ✅ Plan 5 — Horizontal Sharding
- ✅ Plan 6 — Blade Testing UI (this commit)
