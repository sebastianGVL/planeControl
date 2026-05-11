# EV Charger Current-Limit Control Plane — Business Specification

A language-agnostic specification of what the system must do and the
invariants it must preserve. Intended for a team rebuilding the same
functionality in a different stack. Implementation choices that are not
load-bearing on the business behavior are called out explicitly and left
to the implementer.

---

## 1. Purpose

A facility (parking lot, fleet depot, building) has many EV chargers
sharing a single electrical budget. The control plane decides, at every
moment, how many amperes each charger is allowed to draw and pushes that
limit out to the charger over a downstream protocol (OCPP) — fast enough
that operators, partners, safety systems, and schedules feel
near-instant.

The system is the **single source of truth** for the question:
"what should each charger be set to right now, and why?"

It does not measure power, bill customers, or drive the chargers
directly. It owns one decision: the per-charger current limit.

---

## 2. Glossary

| term | meaning |
|---|---|
| **Group** | A set of chargers that share an amperage budget. Typically one building, one parking deck, one fleet depot. |
| **Charger** | A single physical EV charging station. Has a hardware maximum it can deliver irrespective of group share. |
| **Rule** | A directive from some upstream source describing how one or more chargers in a group should be limited. |
| **Source** | A free-form name identifying who produced a rule (an operator, a partner, a safety system, a scheduler). |
| **Priority** | An integer ordering used to resolve conflicts between rules that target the same charger. |
| **Desired state** | The amperage each charger *should* be at, per the current set of rules. The output of resolution. |
| **Applied state** | The amperage each charger has actually been told to set, most recently. The output of dispatch. |
| **Convergence** | Reading desired vs applied for a charger and acting to close the gap. |
| **Downstream gateway** | The external service that translates "set charger X to N amperes" into OCPP commands. Out of scope; we just call it. |
| **Reconciler** | The component that performs convergence per charger. |
| **Resolver** | The component that turns the current rule set + clock into desired state. |

---

## 3. Domain Model

Five first-class entities. Their relationships are simple — everything
hangs off `Group`.

```
        Group ──< has many >── Charger
          │                      │
          │                      │
          │< has many >── Rule (one or more rules per group)
          │
          └── max amperes budget
```

### 3.1 Group

- A name and a numeric maximum amperage budget for the whole group.
- A group's chargers cannot collectively exceed its budget.
- A group can be deleted; doing so cascades to its chargers, their
  desired/applied state, and any rules attached to it.

### 3.2 Charger

- Belongs to exactly one group.
- Has a human-readable name and an external ID (typically the OCPP
  serial number).
- Has a hardware maximum amperage — a ceiling that no rule can exceed
  regardless of group budget headroom.
- Has a per-charger flag: **confirmation required**.
  - **True**: when applying a limit, wait synchronously for the
    downstream gateway to acknowledge before declaring success. Use for
    safety-critical or regulated chargers.
  - **False**: fire-and-forget. Dispatch the command and optimistically
    mark the charger applied. Use for high-volume, latency-sensitive
    chargers where eventual consistency is acceptable.

### 3.3 Rule

The atomic unit of intent. Every rule has:

- **Group** — which group it belongs to.
- **Source** — who produced it (string identifier).
- **Type** — what kind of directive it is (see §4).
- **Priority** — integer, higher = wins (see §5).
- **Status** — `active` or `paused`.
- **Params** — type-specific JSON payload (which charger, how many
  amperes, what schedule, etc.).
- **Effective from / until** — optional time window. Outside this window
  the rule is ignored.
- **Superseded at** — soft-delete timestamp. Once set, the rule is
  invisible to the resolver but kept for audit.
- **Paused by / reason / until** — metadata captured when paused; used
  for audit and optional auto-resume.
- **Created at / updated at** — standard timestamps.

### 3.4 Desired state (one row per charger)

- Charger ID, current desired amperage, the rule ID that produced it,
  and a timestamp.
- Re-written every time the resolver runs for a group.

### 3.5 Applied state (one row per charger)

- Charger ID, last successfully applied amperage, applied-at timestamp,
  retry counter, last error.
- A `dirty` flag indicating the most recent attempt failed and the value
  shown is stale.

### 3.6 Scheduled reconcile (durable timer)

- A row that says "fire a reconcile for group X at time T".
- Inserted when a time-bounded rule is created.
- A sweeper polls and emits a wake-up event for each due row.

### 3.7 Audit

- Append-only log of significant events. The most important kind:
  every apply attempt (success or failure) with timing and error info.

---

## 4. Rule Types

Five rule types. Each is a directive interpretable in isolation; the
resolver composes them by priority.

### 4.1 Fixed cap

> "Charger X is capped at N amperes."

- **Params**: target charger, amperage.
- **Effect**: clamps that charger's allocation to min(requested,
  hardware max, remaining group budget).
- **Use case**: operator manual override, partner demand-response
  profile, hard safety limit.

### 4.2 Even split (fallback)

> "Distribute remaining group budget evenly across chargers that
> haven't been claimed by a higher-priority rule."

- **Params**: none.
- **Effect**: takes whatever group budget is left after all
  higher-priority rules have claimed chargers, divides equally among
  unclaimed chargers, clamped to each charger's hardware max. Leftover
  capacity from clamped chargers is redistributed once. (See §5.4.)
- **Use case**: routine load management. Every group should have one
  even-split rule at priority 0 as the default fallback.

### 4.3 Exclude

> "Charger X must be at 0 amperes."

- **Params**: target charger.
- **Effect**: sets that charger to 0. Does **not** consume any group
  budget — its share is freed for the rest.
- **Use case**: charger offline for maintenance, hardware fault.

### 4.4 Reserve

> "Reserve N amperes for charger X if it draws."

- **Params**: target charger, amperage.
- **Effect**: functionally identical to fixed cap for the purposes of
  the resolver — it claims the charger and consumes that amperage from
  the group budget.
- **Use case**: VIP charger or contractually guaranteed share. The
  separate type exists for semantic auditability ("why does charger X
  always get 32A?" → "because of the reserve rule from partner Y").

### 4.5 Scheduled cap

> "Charger X is capped at N amperes between time A and time B."

- **Params**: target charger, schedule (a list of `{from, to, amperes}`
  periods).
- **Effect**: at any given moment, find the period that contains the
  current time; behave as a fixed cap with that period's amperage.
  Outside any period the rule contributes nothing (a lower-priority
  rule wins instead).
- **Use case**: time-of-use tariff response, daytime/nighttime caps,
  scheduled grid-services obligations.

### 4.6 Extensibility

Adding a new rule type is expected to require:
- A new type identifier.
- A new params shape.
- An interpretation pass in the resolver.
- Optionally, scheduling of time boundaries via the scheduler (§6.6).

Nothing else in the system needs to know about new types.

---

## 5. Conflict Resolution (Priorities)

Multiple rules may target the same charger simultaneously. The system
must resolve to **one** answer per charger, deterministically and quickly.

### 5.1 Priority bands

Priority is a plain integer. Bands are conventions; the resolver does
not care about band names.

```
  900 – 1099   SAFETY            "must apply, override anything else"
  700 –  899   OVERRIDE          operator manual override, grid services
  500 –  699   PARTNER_SCHEDULED external partner profiles, time-based rules
  300 –  499   ROUTINE           routine load management
    0 –  299   FALLBACK          even-split default, system defaults
```

The bands are documentation. New rule sources should pick a value in
the band that matches their authority. Safety beats everything because
its number is bigger.

### 5.2 Eligibility filter

Before resolution, the resolver filters out:

- Rules whose `status` is not `active` (paused rules are invisible).
- Rules whose `supersededAt` is set (soft-deleted rules are invisible).
- Rules whose `effectiveFrom` is in the future or `effectiveUntil` is
  in the past (out-of-window rules are invisible).

For scheduled-cap rules, an additional check at evaluation time finds
the active period; outside any period, the rule contributes nothing
(its priority doesn't claim its charger).

### 5.3 Resolution algorithm

For each group:

1. Start with every charger defaulting to its hardware maximum, with no
   rule attribution. The remaining group budget equals the group's
   total.
2. Walk eligible rules in descending priority order. For ties, newest
   first (by created-at).
3. For each rule:
   - **Fixed cap / reserve / scheduled cap (active period)**: if the
     target charger is not already claimed, allocate the requested
     amperage (clamped to charger hardware max and remaining group
     budget). Mark the charger claimed. Subtract from group budget.
   - **Exclude**: if the target charger is not already claimed,
     allocate 0. Mark claimed. **Do not subtract from group budget.**
   - **Even split**: for every charger not yet claimed, split the
     remaining group budget evenly. Clamp each share to charger
     hardware max. Redistribute any leftover capacity to uncapped
     chargers once. (Single redistribution pass — predictable, may
     leave slack on the table; this is intentional.)
   - Mark all chargers touched by the rule as claimed.
4. After the walk, any charger never touched keeps its default
   (hardware max). This matches the production "send the charger its
   nameplate value when no rule says otherwise" idiom.

**The output is a map: charger → (amperage, source rule).**

### 5.4 Worked example

Group budget: 200 A. Three chargers, each 32 A hardware max.

```
Rule  Type        Priority  Params
────  ─────────   ────────  ──────────────────────────────────
R1    fixedCap        950   charger=A, amperes=0       (safety)
R2    fixedCap        800   charger=B, amperes=20      (override)
R3    fixedCap        600   charger=A, amperes=32      (partner)
R4    evenSplit         0   —                          (fallback)

Walk:
  Start: budget=200, claimed={}
  R1 (950): A → 0A. claimed={A}. budget=200. (no draw)
  R2 (800): B → 20A. claimed={A,B}. budget=180.
  R3 (600): A is claimed → SKIPPED. (priority loses to first-claim-wins)
  R4 (  0): C is unclaimed → 32A (clamped at hardware max). budget=148.

Result:
  A = 0A  attributed to R1 (safety)
  B = 20A attributed to R2 (override)
  C = 32A attributed to R4 (even split fallback)

Unused budget: 148A. (No charger can draw it.)
```

### 5.5 Source attribution

Every desired-state row records the rule ID that won. This is what
"why is this charger at 10A?" surfaces from the audit log.

---

## 6. Rule Lifecycle

### 6.1 Sources & uniqueness — the central invariant

**At most one active rule per (group, source) at any time.**

A source is the *channel*: `manual-cap-PL1-STN-001`,
`partner-volteum`, `safety`, `circuit-breaker`. Two different sources
can both have active rules for the same charger; they fight through
priority. The same source cannot have two active rules; writing a new
one supersedes the old one atomically.

This invariant must be enforced by the **store**, not just the
application — the application enforces it on write, and the store
guarantees it across concurrent writers (e.g. via a unique index
filtered on "not superseded").

### 6.2 Creation

Submitting a rule:
1. If an active rule exists for the same (group, source), mark it
   superseded with the current timestamp **in the same transaction**.
2. Insert the new rule with `status = active`, `superseded_at = null`.
3. In the same transaction, signal that something changed in this
   group (see §7.2).
4. Schedule wall-clock wake-ups if the rule is time-bounded (§6.6).

### 6.3 Update

In-place updates to a non-superseded rule are allowed. They follow the
same notification path as creation. Superseded rules are immutable.

### 6.4 Pause / Resume

Pausing flips `status` to `paused` and records who paused it, why, and
optionally until when. The resolver treats paused rules as invisible —
fall-through to lower priority is automatic.

Resume flips status back to `active` and clears the pause metadata.
Both operations notify in the same way as create/update.

Pause is reversible; supersede is not.

### 6.5 Deletion

Hard delete is not exposed. The "delete" operation soft-deletes by
stamping `superseded_at`. The row stays for audit indefinitely.

### 6.6 Time-bounded rules

Two kinds of time semantics:

1. **`effectiveFrom` / `effectiveUntil`**: the rule is ignored outside
   this window. Either bound can be null (open-ended).
2. **Scheduled-cap profile**: a list of `{from, to, amperes}` periods.
   The rule is "on" only during a period that contains the current
   time.

For each time boundary that matters (every `from`, every `to`, every
non-null `effectiveUntil`), the system must register a durable wake-up
so the resolver re-runs **at that exact moment** for the affected
group. Otherwise nothing would trigger re-evaluation when time itself
crosses a threshold.

The wake-up substrate must:
- Survive process restart (no in-memory timers).
- Be queryable and cancellable.
- Be safe across multiple processes (only one fires each wake-up).

A common implementation: a table of `{group, fire_at, reason}` rows
swept periodically with `SELECT ... FOR UPDATE SKIP LOCKED`. Could also
be a managed workflow engine (Hatchet, Restate, Temporal).
**Do not use in-process timers.**

---

## 7. End-to-End Flow

```
                    ┌────────────────┐
                    │     Caller     │
                    │ (operator UI,  │
                    │  partner API,  │
                    │  safety system)│
                    └────────┬───────┘
                             │
                             │  ① submit rule
                             ▼
       ┌──────────────────────────────────────────┐
       │              Rule store                  │
       │                                          │
       │  - supersede previous active rule        │
       │    for (group, source) atomically        │
       │  - insert new rule                       │
       │  - schedule time-boundary wake-ups       │
       │  - publish "rule changed in group X"     │
       │    AS PART OF the same transaction       │
       └──────────────────────────────────────────┘
                             │
                             │  ② change event
                             ▼
       ┌──────────────────────────────────────────┐
       │               Resolver                   │
       │                                          │
       │  - re-read every active rule for the     │
       │    affected group                        │
       │  - run resolution (§5.3) over rules +    │
       │    chargers + current clock              │
       │  - write desired_state for every charger │
       │    in the group                          │
       │  - signal a wake-up for every charger    │
       │    whose desired value CHANGED           │
       └──────────────────────────────────────────┘
                             │
                             │  ③ per-charger wake-ups (deduplicated)
                             ▼
       ┌──────────────────────────────────────────┐
       │            Work queue                    │
       │                                          │
       │  - one entry per pending charger         │
       │  - signaling the same charger twice      │
       │    while it's already pending: dropped   │
       │  - signaling while it's being processed: │
       │    coalesces — re-enters queue once on   │
       │    completion                            │
       └──────────────────────────────────────────┘
                             │
                             │  ④ pulled by a worker
                             ▼
       ┌──────────────────────────────────────────┐
       │       Reconciler (per-tick logic)        │
       │                                          │
       │  - read desired vs applied for charger   │
       │  - if equal: nothing to do               │
       │  - else: call downstream gateway with    │
       │    desired amperage and the charger's    │
       │    confirmation_required flag            │
       │  - on success: write applied_state       │
       │  - on failure: write applied_state with  │
       │    error; requeue with backoff           │
       │  - emit apply-attempted event for audit  │
       └──────────────────────────────────────────┘
                             │
                             │  ⑤ HTTP / messaging
                             ▼
       ┌──────────────────────────────────────────┐
       │  Downstream OCPP gateway (external)      │
       │                                          │
       │  Translates "set charger X to N A" into  │
       │  OCPP commands to the physical charger.  │
       │  Out of scope.                           │
       └──────────────────────────────────────────┘


  Side channels (off the hot path):

   ┌──────────────────┐         ┌─────────────────────────┐
   │ Scheduled wake-up│ ──────▶ │  Resolver (entry ② path)│
   │ store + sweeper  │         │  re-runs for the group  │
   └──────────────────┘         └─────────────────────────┘

   ┌──────────────────┐         ┌─────────────────────────┐
   │ apply-attempted  │ ──────▶ │  Audit store            │
   │ event            │ batched │  (non-blocking writes)  │
   └──────────────────┘         └─────────────────────────┘
```

### 7.1 What is on the hot path

Only steps ①–④ contribute to the **rule write → command dispatched**
latency budget (§8). Steps ⑤ and the side channels are off the budget.

### 7.2 The change event

Between rule store and resolver, **the change event must be carried in
the same transaction as the rule write**. Subscribers may not observe
the event before the rule is durably committed. There is no acceptable
alternative — observing an event without the corresponding row leads
to subtle bugs that are essentially impossible to test.

Common substrates: Postgres `LISTEN`/`NOTIFY` (notifications are
delivered post-commit), a transactional outbox table with a poller,
Debezium-style change capture. Choose one that gives you transactional
publication.

### 7.3 Signal coalescing per charger

If a charger's desired value changes three times in 50 ms, the
reconciler must perform **one** apply with the latest value, not three.
This is a hard requirement. Properties of the work queue that achieve
it:

- A key (charger ID) is in the queue at most once.
- Signaling a key while it is being processed marks it dirty; the dirty
  bit causes a single re-enqueue when processing finishes.
- The reconciler reads desired state from the store *at tick time*, not
  from the signal payload. The payload is a doorbell, not a message.

### 7.4 Per-charger failure isolation

A stuck or failing charger must not block reconciles for other
chargers. Properties to achieve this:

- The unit of failure is one charger's tick.
- Errors caught at the worker level; the worker continues to the next
  key.
- Backoff state is per-charger.

---

## 8. Service-Level Targets

| metric | target | notes |
|---|---|---|
| **Rule write → command dispatched** | < 100 ms (p99) | The SLA. "Dispatched" = the outbound call to the downstream gateway has been initiated. Anything past dispatch is excluded. |
| **API rule write roundtrip** | < 50 ms (p95) | Client-observed POST/PATCH time. |
| **Cold start convergence** | All chargers reflect current rules within 10 s of process start. | The reconciler must seed itself with every known charger at boot. |
| **Time-boundary precision** | < 2 s (p99) | When a scheduled period boundary passes, the resolver re-runs within this window. The 1 s scheduler poll dominates. |
| **Audit row durability** | Best-effort | Bounded queue; under sustained pressure, oldest entries may be dropped to avoid OOM. Audit is observability, not the source of truth. |

The 100 ms SLA assumes:
- Postgres on the same network as the application.
- Downstream gateway reachable with sub-10 ms RTT.
- Modest load (< 1000 rule changes per second per pod).

Beyond these conditions the SLA must be re-evaluated with measurements.

---

## 9. Failure Handling & Resilience

### 9.1 Downstream gateway returns an error or hangs

- Mark the charger's applied state as failed with the error message.
- Increment retry count.
- Requeue with exponential backoff (recommended: start 250 ms,
  double per failure, cap at 30 s).
- Emit an apply-attempted event with `ok = false`.

### 9.2 Reconciler tick crashes unexpectedly

- Worker catches the exception and proceeds to the next key.
- The crashed charger is requeued with the current backoff delay.
- No worker is ever lost; no other charger is affected.

### 9.3 Change event missed or delayed

- The system must be **convergent**, not merely event-driven. Every
  consumer must derive state from the store, treating events as
  doorbells.
- After any disconnect / restart, a full re-resolution must run to
  recover from possibly-missed events.

### 9.4 Process restart

- Pending in-memory work is lost; that's fine, because:
  - Time-bound wake-ups are durable (scheduled-reconcile store).
  - On boot, every charger is signaled so the reconciler picks up any
    drift between desired and applied.
- No charger's correctness depends on a particular pod staying alive.

### 9.5 Postgres unavailable

- The rule write API returns 5xx until the database recovers.
- Existing in-flight reconciles continue with backoff.
- Once Postgres is back, the change-event substrate must trigger a
  full re-resolution to recover from any missed notifications during
  the outage.

### 9.6 Patterns deferred (and why)

The following are real production patterns this prototype does NOT
implement; teams scaling beyond pilot deployments should plan for them.

- **Per-source retry policy.** A safety circuit may need zero retries
  while a partner profile gets five. Today, all sources share one
  policy.
- **Circuit breaker as a rule.** When retries exhaust for a charger,
  insert an automatic rule at priority ≥ safety, amperage=0, with a
  short expiry. Elegant because it makes the breaker observable just
  like any other rule.
- **Async charger acknowledgments correlated by command ID.** When
  fire-and-forget is the norm but you still want eventual confirmation,
  embed a command ID, store pending commands in a correlation table,
  and reconcile when the charger responds on its own channel. Requires
  a durable timeout sweeper.
- **Combined applied/audit log.** Today they are two tables; a single
  append-only "applied limit history" with `pending → success/failed`
  transitions reduces correlation work.

---

## 10. Observability & Audit

### 10.1 Apply-attempted event

Every reconciler tick that calls the downstream emits one
apply-attempted event with at minimum:

- Charger ID, group ID.
- Desired amperage, applied amperage (or null on failure).
- Outcome (ok / not ok), error message if any.
- Duration of the downstream call.
- Timestamp.

These events are the primary debugging signal. They feed the audit log.

### 10.2 Audit log

An append-only store of apply-attempted events. Properties:

- Writes are **non-blocking** from the reconciler's perspective. The
  reconciler must never await an audit write.
- Batching is encouraged (write 100 rows or every 500 ms, whichever
  comes first).
- Under sustained pressure, oldest queued entries may be dropped to
  preserve memory. **Never trade memory for audit history.**

### 10.3 Metrics to instrument

| metric | what it tells you |
|---|---|
| Rule writes per second (by source, type, outcome) | Inbound pressure |
| Resolver passes per second + duration histogram | Resolver health |
| Work queue depth, in-flight count | Backpressure |
| Per-charger backoff state count > 0 | How many chargers are failing |
| Apply attempts per second (by outcome) | Downstream health |
| Apply duration histogram (by sync vs async) | Downstream latency |
| Drift count (desired != applied for > 1s) | Convergence health |

### 10.4 Status surfaces

Two read-paths must be available:

- **Per group**: list of chargers with current desired / applied / drift
  / source rule attribution.
- **Per rule**: full history including who superseded whom and when.

---

## 11. External Integration

### 11.1 Downstream OCPP gateway

- Out of scope; an external service.
- The control plane calls it with `{ chargerId, amperes, awaitAck }`.
- For `awaitAck = true`: response includes the actual applied
  amperage; the control plane trusts that value.
- For `awaitAck = false`: the call returns immediately; the control
  plane optimistically marks applied = requested.
- The downstream gateway is allowed to fail; the control plane retries
  per §9.1.

### 11.2 Transport choice (HTTP vs messaging)

The required behavior is "command sent to gateway, response (or none)
received in bounded time". Both synchronous HTTP and asynchronous
messaging satisfy this if:

- Sync paths return within a bounded timeout.
- Async paths have a correlation mechanism for the eventual response.

HTTP with a connection pool is the simplest correct implementation.
Use messaging when the downstream is itself a long-running queue
consumer or when multi-consumer fan-out is required.

---

## 12. Scalability Model

The system must support horizontal scale to **multiple processes**, with
the fleet partitioned across them.

### 12.1 Partition key

Recommended: shard by **group ID**. A group is the atomic unit of
resolution; placing all chargers of one group on one shard avoids
cross-shard coordination.

### 12.2 Ownership mechanism

A pod runs reconcilers for chargers in groups it owns. Two viable
patterns:

- **Static hash sharding**: `hash(groupId) % totalPods == myIndex`.
  Simple. Rebalancing on scale-up requires draining + reassignment.
- **Lease-based sharding**: a `shard_leases` table; each pod claims
  shards with a TTL and renews. On crash, another pod picks up the
  lease. Handles rebalancing gracefully.

Implementer's choice. The required behavior is: at most one process
acts on a charger at a time, and chargers are reassigned on pod
join/leave without losing work.

### 12.3 Per-process limits

Recommended budgets per pod:

- Up to ~50,000 chargers per pod. Beyond that, memory for active work
  queue entries and metrics can become noticeable; shard further.
- Reconciler concurrency ≈ 100–200. Higher mostly costs DB connections
  rather than CPU.
- The work queue must use bounded memory proportional to *active* work,
  not total chargers.

### 12.4 Cold start cost

On boot, the system enumerates owned chargers and signals each so the
reconciler can converge any drift. For 50,000 chargers this is one
indexed query and ~50,000 enqueue ops — well under a second.

### 12.5 Multi-region

Not addressed in this spec. The simplest pattern is independent
deployments per region with no cross-region rule sharing.

---

## 13. Required Operations (API surface)

The control plane must expose at least:

| operation | description |
|---|---|
| **Create rule** | Submit a new rule. Atomically supersedes any active rule with the same (group, source). |
| **Update rule** | Mutate a non-superseded rule's params, priority, or window. |
| **Pause rule** | Mark rule paused with optional metadata (who, why, until). Idempotent on already-paused. |
| **Resume rule** | Reactivate a paused rule. Idempotent on already-active. |
| **Delete rule** | Soft-delete (supersede with no replacement). |
| **List rules** | Filter by group, status, source, type. Always returns superseded rules visibly distinct from active ones. |
| **Get desired/applied state** | For one or all chargers in a group. Includes attribution to the winning rule. |
| **Get audit history** | Apply attempts, supersession chains. |

Transport (REST, gRPC, GraphQL) is implementer's choice.

---

## 14. Invariants & Don'ts

### Hard invariants

1. **At most one active rule per (group, source).** Enforced in store
   and application.
2. **Rule writes are transactional with their change-event publication.**
   No event can be observed without its row being committed.
3. **Convergence reads from the store, not from events.** Events are
   doorbells.
4. **Signal coalescing per charger.** Multiple wake-ups collapse to one
   tick at the latest desired value.
5. **Per-charger failure isolation.** A stuck charger never blocks
   another.
6. **Time-boundary wake-ups are durable.** Process restart must not
   lose them.
7. **Audit is non-blocking from the hot path.** Reconciler never
   awaits audit.

### Things teams commonly try and should not

- **Do not use in-process timers** (`setTimeout`-equivalents) for rule
  expiry or scheduled-cap boundaries. Use the durable wake-up store.
- **Do not embed the new desired value in the change event** and have
  the reconciler trust it. Read from the store.
- **Do not retry at the HTTP layer** of the downstream client. Retries
  live in the reconciler so per-charger backoff state is honored.
- **Do not introduce a separate `archived` status** alongside
  `superseded_at`. There is exactly one axis for "this rule is gone":
  the superseded timestamp.
- **Do not pre-spawn a worker per charger** if you expect more than a
  few tens of thousands of chargers. Use a keyed work queue and a
  fixed pool. (For ≤ 50k chargers, a worker per charger is correct and
  simpler.)
- **Do not assume rule deletion needs an event.** Soft-delete is a
  rule write; the same change-event path fires.

---

## 15. Acceptance Test Scenarios

A correct implementation must pass at least the following. Each is a
black-box scenario the team can verify against their build.

### S1 — Single fixed cap

Pre: group of 6 chargers (32 A each), 200 A budget, no rules.
Action: create `fixedCap`, charger X, 10 A, priority 800.
Expect:
- Within 100 ms, the downstream gateway receives "set X to 10 A".
- Desired state for X is 10 A attributed to the new rule.
- Other chargers receive their hardware max via even-split fallback.

### S2 — Priority wins regardless of order

Pre: group of 3 chargers, no rules.
Action: create `fixedCap` charger A=20 A priority 600, then
`fixedCap` charger A=10 A priority 800, then `fixedCap` charger A=5 A
priority 950.
Expect: charger A ends up at 5 A. Lower-priority rules remain in the
store but do not affect resolution.

### S3 — Supersede-on-create

Pre: group of 1 charger, one active `fixedCap` with source
`partner-x`, amperes=15.
Action: create another `fixedCap` source `partner-x`, amperes=8.
Expect:
- Within 100 ms, charger is at 8 A.
- The original rule has `superseded_at` set, status still `active`,
  amperage unchanged.
- Only the new rule has `superseded_at = null`.
- The store rejects (or atomically resolves) attempts to insert two
  active rules with the same (group, source) under concurrent load.

### S4 — Pause and resume

Pre: from S1, the priority-800 cap is active.
Action 1: pause the rule.
Expect: within 100 ms, charger X falls back to its even-split share.
The rule still exists with `status=paused`.
Action 2: resume the rule.
Expect: within 100 ms, charger X is capped at 10 A again.

### S5 — Exclude does not consume budget

Pre: group of 4 chargers 32 A each, 200 A budget, even-split only.
Without exclude: each charger gets 32 A (128 A used, 72 A unused
because clamped).
Action: create `exclude` for charger D.
Expect: charger D is at 0 A. A, B, C are still at 32 A each.
The 200 A budget is not consumed by the exclude rule.

### S6 — Scheduled cap activates and deactivates

Pre: charger X, no rules.
Action: create `scheduledCap` for X with one period from now+10s to
now+15s, amperes=5.
Expect:
- Charger X is at default (hardware max) until the period starts.
- Within 2 s of the period's start, charger X is at 5 A.
- Within 2 s of the period's end, charger X returns to default.

### S7 — Time-bounded rule expiry

Pre: charger Y, no rules.
Action: create `fixedCap` for Y, amperes=12, `effectiveUntil` = now+10s.
Expect:
- For 10 s, charger Y is at 12 A.
- Within 2 s of expiry, charger Y returns to default. **No external
  signal is required to trigger this.**

### S8 — Signal coalescing under burst

Action: in under 100 ms, write 50 different `fixedCap` rules to the
same charger using the same source (each one supersedes the previous).
The last value is, say, 17 A.
Expect:
- The downstream gateway receives **fewer than 50 commands**
  (target: ≤ 5, ideally 1-2).
- The final value seen by the gateway is 17 A.
- No intermediate value is "stuck" — within 100 ms of the last write,
  the charger is at 17 A.

### S9 — Failure isolation

Pre: 10 chargers under various rules, all converged.
Action: configure the downstream gateway to fail for charger X with
500 errors for the next 5 s. During that window, write a new cap for
charger Y.
Expect:
- Charger Y converges within 100 ms (X's failure does not block Y).
- Charger X is retried with backoff during the failure window.
- After the window, charger X recovers without manual intervention.

### S10 — Cold-start convergence

Action: stop the control plane, then start it again. While stopped,
modify `applied_state` for charger Z to a wrong value.
Expect:
- Within 10 s of restart, charger Z's applied state is corrected to
  match desired state (one downstream call observed).

---

## 16. Reference timing measured on the prototype

For calibration. Single-pod, Postgres on loopback, mock gateway with
30–250 ms simulated work. p50 across 20 iterations:

| measurement | fire-and-forget | sync (awaitAck) |
|---|---|---|
| API roundtrip | 9 ms | 9 ms |
| Rule write → dispatch | **13 ms** | **14 ms** |
| Downstream call duration | 0 ms | 132 ms |
| Rule write → applied | 13 ms | 146 ms |

The 100 ms SLA is on the **dispatch** column, which leaves headroom for
network variance, GC pauses, and load.

---

## 17. Out of scope

- Authentication and authorization of who may submit which rules.
- Pricing, billing, or kWh measurement.
- The OCPP gateway itself.
- UI for operators.
- Multi-region replication.
- Charger firmware management.

These are real and important but live in adjacent systems.

---

## 18. Summary

Build a system that:

1. Accepts rules from many sources, each rule a directive about how to
   limit one or more chargers in a group.
2. Resolves conflicts by integer priority, with the source-uniqueness
   invariant enforced by the store.
3. Translates the resolved state into actual commands to a downstream
   gateway, fast enough that operators feel near-instant.
4. Is self-correcting: every component derives state from the store,
   never trusts a payload it received.
5. Scales horizontally by partitioning groups across processes.

Everything else — language, framework, transport, store technology —
is implementer's choice.

