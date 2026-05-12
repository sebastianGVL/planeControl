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

## Plan status

- ✅ Plan 1 — Foundation & Domain Core (this commit)
- ✅ Plan 2 — Persistence, Actions & REST API (this commit)
- ⏳ Plan 3 — Resolution Pipeline & Mock Gateway
- ⏳ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ⏳ Plan 5 — Horizontal Sharding
