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

## Layout

- `control-plane/` — main Laravel app
- `mock-ocpp-gateway/` — simulated OCPP gateway (added in Plan 3)

## Plan status

- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway
- ✅ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ✅ Plan 5 — Horizontal Sharding (this commit)
