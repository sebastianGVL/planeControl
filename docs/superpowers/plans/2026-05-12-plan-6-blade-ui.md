# Plan 6 — Blade Testing UI Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A server-rendered Blade UI under `/` that exposes every Application Action and lets a human test the full system in a browser — create groups/chargers/rules, pump daemons on demand, watch drift correct, inject gateway failures, inspect outbox/work-queue/scheduled/shard state.

**Architecture:** Pure Blade views (no JS framework). Tailwind via CDN script tag (zero build). HTMX via CDN for two specific things: pump-button responses without page navigation, and auto-poll on group detail while drift converges. UI controllers under `App\Http\Controllers\Ui\*` call the SAME Application Actions the API controllers use — no duplicated business logic. URL namespace `/` (root) for UI, `/api/v1/*` already taken by Plan 2's REST API.

**Tech Stack:** Laravel 12 Blade, Tailwind via CDN, HTMX via CDN. No Vite. No new Composer packages.

**Spec section coverage:** §13 (every API operation is exposed through the UI too — this is an additional surface, not a replacement). §15 acceptance scenarios become manually visually verifiable in addition to the existing automated tests.

**Plans 1–5 prerequisites (all merged to `main`):** 228 tests green. All 10 acceptance scenarios pass. Full hot path live. Mock OCPP gateway running on `localhost:8081`. `control_plane.single_pod=true` by default.

---

## File map

**Routes**
- Modify: `control-plane/routes/web.php` — replace Laravel scaffolding with our UI routes

**Layout + partials**
- Create: `control-plane/resources/views/layouts/app.blade.php`
- Create: `control-plane/resources/views/partials/flash.blade.php`
- Create: `control-plane/resources/views/partials/nav.blade.php`
- Create: `control-plane/resources/views/partials/drift-dot.blade.php`
- Create: `control-plane/resources/views/partials/rule-params-summary.blade.php`

**Controllers** (all under `App\Http\Controllers\Ui\`)
- Create: `control-plane/app/Http/Controllers/Ui/DashboardController.php`
- Create: `control-plane/app/Http/Controllers/Ui/GroupsController.php`
- Create: `control-plane/app/Http/Controllers/Ui/ChargersController.php`
- Create: `control-plane/app/Http/Controllers/Ui/RulesController.php`
- Create: `control-plane/app/Http/Controllers/Ui/AuditController.php`
- Create: `control-plane/app/Http/Controllers/Ui/SystemController.php`
- Create: `control-plane/app/Http/Controllers/Ui/PumpController.php`
- Create: `control-plane/app/Http/Controllers/Ui/GatewayController.php`

**Views**
- `dashboard.blade.php`
- `groups/index.blade.php`, `groups/show.blade.php`, `groups/_charger_form.blade.php`
- `rules/index.blade.php`, `rules/new_fixed_cap.blade.php`, `rules/new_reserve.blade.php`, `rules/new_exclude.blade.php`, `rules/new_even_split.blade.php`, `rules/new_scheduled_cap.blade.php`, `rules/show.blade.php`, `rules/edit.blade.php`
- `audit.blade.php`
- `system.blade.php`
- `gateway.blade.php`

**Tests** (smoke only — not exhaustive; the underlying logic is already 228-tests-tested)
- `control-plane/tests/Feature/Ui/SmokeTest.php` — every UI route returns 200 with expected text

---

## How to read this plan

Each task creates one set of related views + their controller(s) + a smoke test. Tasks compile and ship independent runnable UI slices. Run `php artisan serve --port=8000` from `control-plane/` and open `http://localhost:8000` to verify in a browser.

NO `Co-Authored-By:` trailers. NO commit body. Single-line `feat(ui): ...` or `test(ui): ...` commit messages.

---

# Task 1: Foundation — layout, routes, navbar

**Files:**
- Modify: `control-plane/routes/web.php`
- Create: `control-plane/resources/views/layouts/app.blade.php`
- Create: `control-plane/resources/views/partials/nav.blade.php`
- Create: `control-plane/resources/views/partials/flash.blade.php`
- Create: `control-plane/resources/views/dashboard.blade.php`
- Create: `control-plane/app/Http/Controllers/Ui/DashboardController.php`
- Test: `control-plane/tests/Feature/Ui/SmokeTest.php`

- [ ] **Step 1: Replace `routes/web.php`**

`control-plane/routes/web.php`:

```php
<?php

use App\Http\Controllers\Ui\AuditController;
use App\Http\Controllers\Ui\ChargersController;
use App\Http\Controllers\Ui\DashboardController;
use App\Http\Controllers\Ui\GatewayController;
use App\Http\Controllers\Ui\GroupsController;
use App\Http\Controllers\Ui\PumpController;
use App\Http\Controllers\Ui\RulesController;
use App\Http\Controllers\Ui\SystemController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'show'])->name('dashboard');

// Groups + chargers (created in Task 2)
Route::get('/groups',                       [GroupsController::class, 'index'])->name('groups.index');
Route::post('/groups',                      [GroupsController::class, 'store'])->name('groups.store');
Route::get('/groups/{group}',               [GroupsController::class, 'show'])->name('groups.show');
Route::delete('/groups/{group}',            [GroupsController::class, 'destroy'])->name('groups.destroy');
Route::post('/groups/{group}/chargers',     [ChargersController::class, 'store'])->name('chargers.store');

// Rules (created in Task 3)
Route::get('/groups/{group}/rules/new',     [RulesController::class, 'create'])->name('rules.create');
Route::post('/groups/{group}/rules',        [RulesController::class, 'store'])->name('rules.store');
Route::get('/rules/{rule}',                 [RulesController::class, 'show'])->name('rules.show');
Route::get('/rules/{rule}/edit',            [RulesController::class, 'edit'])->name('rules.edit');
Route::put('/rules/{rule}',                 [RulesController::class, 'update'])->name('rules.update');
Route::post('/rules/{rule}/pause',          [RulesController::class, 'pause'])->name('rules.pause');
Route::post('/rules/{rule}/resume',         [RulesController::class, 'resume'])->name('rules.resume');
Route::delete('/rules/{rule}',              [RulesController::class, 'destroy'])->name('rules.destroy');

// Observability (Task 4)
Route::get('/audit',                        [AuditController::class, 'index'])->name('audit');
Route::get('/system',                       [SystemController::class, 'index'])->name('system');

// Daemons + gateway (Task 5)
Route::post('/pump/{which}',                [PumpController::class, 'pump'])
    ->where('which', 'all|outbox|scheduler|reconciler|audit|boot-converge')
    ->name('pump');
Route::get('/gateway',                      [GatewayController::class, 'show'])->name('gateway.show');
Route::post('/gateway/reset',               [GatewayController::class, 'reset'])->name('gateway.reset');
Route::post('/gateway/inject-failure',      [GatewayController::class, 'injectFailure'])->name('gateway.inject');
```

- [ ] **Step 2: Layout file**

`control-plane/resources/views/layouts/app.blade.php`:

```blade
<!doctype html>
<html lang="en" class="bg-slate-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Control Plane' }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/htmx.org@2.0.4"></script>
    @if (!empty($autoRefresh))
        <meta http-equiv="refresh" content="{{ (int) $autoRefresh }}">
    @endif
</head>
<body class="text-slate-800">
    @include('partials.nav')
    <main class="max-w-7xl mx-auto px-6 py-6">
        @include('partials.flash')
        {{ $slot ?? '' }}
        @yield('content')
    </main>
</body>
</html>
```

- [ ] **Step 3: Navbar partial**

`control-plane/resources/views/partials/nav.blade.php`:

```blade
<nav class="bg-slate-900 text-slate-100">
    <div class="max-w-7xl mx-auto px-6 py-3 flex items-center gap-6">
        <a href="{{ route('dashboard') }}" class="font-bold text-lg">EV Control Plane</a>
        <a href="{{ route('groups.index') }}" class="hover:text-white {{ request()->is('groups*') ? 'text-white' : 'text-slate-300' }}">Groups</a>
        <a href="{{ route('audit') }}" class="hover:text-white {{ request()->is('audit') ? 'text-white' : 'text-slate-300' }}">Audit</a>
        <a href="{{ route('system') }}" class="hover:text-white {{ request()->is('system') ? 'text-white' : 'text-slate-300' }}">System</a>
        <a href="{{ route('gateway.show') }}" class="hover:text-white {{ request()->is('gateway*') ? 'text-white' : 'text-slate-300' }}">Gateway</a>
        <div class="ml-auto flex items-center gap-2">
            <form method="POST" action="{{ route('pump', 'all') }}">
                @csrf
                <button class="bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 rounded text-sm font-medium">
                    ▶ Pump all daemons
                </button>
            </form>
        </div>
    </div>
</nav>
```

- [ ] **Step 4: Flash partial**

`control-plane/resources/views/partials/flash.blade.php`:

```blade
@if (session('success'))
    <div class="mb-4 px-4 py-3 rounded bg-emerald-100 border border-emerald-300 text-emerald-900">
        {{ session('success') }}
    </div>
@endif
@if (session('error'))
    <div class="mb-4 px-4 py-3 rounded bg-red-100 border border-red-300 text-red-900">
        {{ session('error') }}
    </div>
@endif
@if ($errors->any())
    <div class="mb-4 px-4 py-3 rounded bg-red-100 border border-red-300 text-red-900">
        <ul class="list-disc ml-5">
            @foreach ($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif
```

- [ ] **Step 5: DashboardController**

`control-plane/app/Http/Controllers/Ui/DashboardController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function show(): View
    {
        $stats = [
            'groups'              => DB::table('groups')->count(),
            'chargers'            => DB::table('chargers')->count(),
            'active_rules'        => DB::table('rules')->whereNull('superseded_at')->count(),
            'outbox_pending'      => DB::table('outbox_events')->whereNull('processed_at')->count(),
            'queue_depth'         => DB::table('charger_work_queue')->count(),
            'queue_claimed'       => DB::table('charger_work_queue')->whereNotNull('claimed_at')->count(),
            'queue_dirty'         => DB::table('charger_work_queue')->where('dirty', true)->count(),
            'scheduled_pending'   => DB::table('scheduled_reconciles')->whereNull('fired_at')->count(),
            'scheduled_next_at'   => DB::table('scheduled_reconciles')->whereNull('fired_at')->orderBy('fire_at')->value('fire_at'),
            'audit_recent'        => DB::table('audit_events')->orderByDesc('id')->limit(10)->get(),
        ];

        $groups = DB::table('groups')
            ->orderBy('name')
            ->limit(50)
            ->get();

        return view('dashboard', compact('stats', 'groups'));
    }
}
```

- [ ] **Step 6: Dashboard view**

`control-plane/resources/views/dashboard.blade.php`:

```blade
<x-layouts.app :title="'Dashboard'" :auto-refresh="2">
    <h1 class="text-2xl font-bold mb-4">Dashboard</h1>

    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
        @php
            $card = function($label, $value, $sub = null) {
                return '<div class="bg-white rounded shadow-sm p-4">
                    <div class="text-xs uppercase text-slate-500">' . $label . '</div>
                    <div class="text-2xl font-bold">' . e($value) . '</div>
                    ' . ($sub ? '<div class="text-xs text-slate-500 mt-1">' . e($sub) . '</div>' : '') . '
                </div>';
            };
        @endphp
        {!! $card('Groups',      $stats['groups']) !!}
        {!! $card('Chargers',    $stats['chargers']) !!}
        {!! $card('Active rules',$stats['active_rules']) !!}
        {!! $card('Outbox pending', $stats['outbox_pending']) !!}
        {!! $card('Queue depth', $stats['queue_depth'],
            "{$stats['queue_claimed']} claimed · {$stats['queue_dirty']} dirty") !!}
        {!! $card('Scheduled pending', $stats['scheduled_pending'],
            $stats['scheduled_next_at'] ? "next: {$stats['scheduled_next_at']}" : 'idle') !!}
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <section class="bg-white rounded shadow-sm p-4">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-lg font-semibold">Groups</h2>
                <a href="{{ route('groups.index') }}" class="text-sm text-blue-600 hover:underline">all →</a>
            </div>
            <ul class="divide-y">
                @forelse ($groups as $g)
                    <li class="py-2 flex items-center justify-between">
                        <a href="{{ route('groups.show', $g->id) }}" class="text-blue-700 hover:underline">{{ $g->name }}</a>
                        <span class="text-xs text-slate-500">{{ $g->max_amperes }} A budget</span>
                    </li>
                @empty
                    <li class="py-2 text-slate-500 text-sm">No groups yet. <a href="{{ route('groups.index') }}" class="text-blue-600 underline">Create one</a>.</li>
                @endforelse
            </ul>
        </section>

        <section class="bg-white rounded shadow-sm p-4">
            <h2 class="text-lg font-semibold mb-3">Recent gateway calls</h2>
            <table class="w-full text-sm">
                <thead class="text-left text-xs uppercase text-slate-500">
                    <tr><th>When</th><th>Type</th><th>Charger</th><th>Payload</th></tr>
                </thead>
                <tbody class="divide-y">
                    @forelse ($stats['audit_recent'] as $row)
                        @php $p = is_string($row->payload) ? json_decode($row->payload, true) : $row->payload; @endphp
                        <tr>
                            <td class="py-1 text-slate-500 text-xs whitespace-nowrap">{{ $row->occurred_at }}</td>
                            <td class="py-1">
                                @if (($p['ok'] ?? false) === true)
                                    <span class="inline-block px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 text-xs">ok</span>
                                @else
                                    <span class="inline-block px-1.5 py-0.5 rounded bg-red-100 text-red-800 text-xs">fail</span>
                                @endif
                            </td>
                            <td class="py-1 text-xs font-mono">{{ substr($row->charger_id ?? '', 0, 8) }}…</td>
                            <td class="py-1 text-xs">
                                desired={{ $p['desired'] ?? '?' }}
                                {{ isset($p['applied']) ? "→ applied={$p['applied']}" : ($p['error'] ?? '') }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-2 text-slate-500 text-sm">No audit events yet — create a rule and pump.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</x-layouts.app>
```

> **Note**: `<x-layouts.app>` uses Laravel's Blade component shorthand for `layouts/app.blade.php`. The `:auto-refresh="2"` makes the dashboard refresh every 2 s — handy while watching the pump-all button work.

- [ ] **Step 7: Smoke test**

`control-plane/tests/Feature/Ui/SmokeTest.php`:

```php
<?php

namespace Tests\Feature\Ui;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_loads(): void
    {
        $this->get('/')->assertStatus(200)->assertSee('Dashboard');
    }
}
```

- [ ] **Step 8: Run + manual check**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SmokeTest
cd control-plane && php artisan serve --port=8000 &
sleep 1 && curl -s http://localhost:8000 | head -20
kill %1
```

Expected: smoke test green; `curl` returns HTML containing `Dashboard`.

- [ ] **Step 9: Commit**

```bash
git add control-plane/routes/web.php \
        control-plane/resources/views/layouts/ \
        control-plane/resources/views/partials/ \
        control-plane/resources/views/dashboard.blade.php \
        control-plane/app/Http/Controllers/Ui/DashboardController.php \
        control-plane/tests/Feature/Ui/SmokeTest.php
git commit -m "feat(ui): add layout, navbar, dashboard with system stats"
```

---

# Task 2: Groups + Chargers UI

**Files:**
- Create: `control-plane/app/Http/Controllers/Ui/GroupsController.php`
- Create: `control-plane/app/Http/Controllers/Ui/ChargersController.php`
- Create: `control-plane/resources/views/groups/index.blade.php`
- Create: `control-plane/resources/views/groups/show.blade.php`
- Create: `control-plane/resources/views/partials/drift-dot.blade.php`
- Modify: `control-plane/tests/Feature/Ui/SmokeTest.php` (add more cases)

- [ ] **Step 1: GroupsController**

`control-plane/app/Http/Controllers/Ui/GroupsController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\DesiredStateRepository;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class GroupsController extends Controller
{
    public function index(): View
    {
        $groups = DB::table('groups')
            ->leftJoin('chargers', 'groups.id', '=', 'chargers.group_id')
            ->groupBy('groups.id', 'groups.name', 'groups.max_amperes', 'groups.created_at')
            ->orderBy('groups.name')
            ->select(
                'groups.*',
                DB::raw('COUNT(chargers.id) AS charger_count'),
            )
            ->get();

        return view('groups.index', compact('groups'));
    }

    public function store(Request $request, CreateGroupAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'max_amperes' => ['required', 'integer', 'min:1'],
        ]);

        $group = $action->execute(new CreateGroupInput(
            name: $data['name'],
            maxAmperes: (int) $data['max_amperes'],
        ));

        return redirect()->route('groups.show', $group->id->uuid)
            ->with('success', "Group '{$group->name}' created.");
    }

    public function show(
        string $group,
        GroupRepository $groups,
        DesiredStateRepository $desired,
        AppliedStateRepository $applied,
    ): View {
        $g = $groups->get(new GroupId($group));

        $chargerRows = DB::table('chargers')
            ->where('group_id', $g->id->uuid)
            ->orderBy('name')
            ->get();

        $statuses = [];
        foreach ($chargerRows as $row) {
            $cid = new \App\Domain\Common\ChargerId($row->id);
            $d = $desired->forCharger($cid);
            $a = $applied->forCharger($cid);
            $statuses[$row->id] = [
                'row'             => $row,
                'desired_amperes' => $d?->amperes->value,
                'applied_amperes' => $a->amperes,
                'source_rule_id'  => $d?->sourceRuleId?->uuid,
                'last_error'      => $a->lastError,
                'retry_count'     => $a->retryCount,
            ];
        }

        $rules = DB::table('rules')
            ->where('group_id', $g->id->uuid)
            ->whereNull('superseded_at')
            ->orderByDesc('priority')
            ->orderByDesc('created_at')
            ->get();

        return view('groups.show', compact('g', 'statuses', 'rules'));
    }

    public function destroy(string $group, GroupRepository $groups): RedirectResponse
    {
        $g = $groups->get(new GroupId($group));
        $groups->delete($g->id);

        return redirect()->route('groups.index')
            ->with('success', "Group '{$g->name}' deleted.");
    }
}
```

- [ ] **Step 2: ChargersController**

`control-plane/app/Http/Controllers/Ui/ChargersController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ChargersController extends Controller
{
    public function store(string $group, Request $request, CreateChargerAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'external_id'           => ['required', 'string', 'max:255'],
            'hardware_max_amperes'  => ['required', 'integer', 'min:1'],
            'confirmation_required' => ['sometimes', 'boolean'],
        ]);

        $action->execute(new CreateChargerInput(
            groupId: $group,
            name: $data['name'],
            externalId: $data['external_id'],
            hardwareMaxAmperes: (int) $data['hardware_max_amperes'],
            confirmationRequired: (bool) ($data['confirmation_required'] ?? false),
        ));

        return redirect()->route('groups.show', $group)
            ->with('success', "Charger '{$data['name']}' created.");
    }
}
```

- [ ] **Step 3: drift-dot partial**

`control-plane/resources/views/partials/drift-dot.blade.php`:

```blade
@props(['desired' => null, 'applied' => null, 'error' => null])
@php
    $color = 'bg-slate-300';      // unknown
    $label = 'unknown';
    if ($error) {
        $color = 'bg-red-500';
        $label = 'error: ' . $error;
    } elseif ($applied === null) {
        $color = 'bg-amber-400';
        $label = 'never applied';
    } elseif ($applied === $desired) {
        $color = 'bg-emerald-500';
        $label = 'in sync';
    } else {
        $color = 'bg-red-500';
        $label = "drift: applied={$applied} desired={$desired}";
    }
@endphp
<span class="inline-block w-2.5 h-2.5 rounded-full {{ $color }}" title="{{ $label }}"></span>
```

- [ ] **Step 4: groups/index.blade.php**

`control-plane/resources/views/groups/index.blade.php`:

```blade
<x-layouts.app :title="'Groups'">
    <div class="flex items-center justify-between mb-4">
        <h1 class="text-2xl font-bold">Groups</h1>
    </div>

    <section class="bg-white rounded shadow-sm p-4 mb-6">
        <h2 class="text-base font-semibold mb-3">Create group</h2>
        <form method="POST" action="{{ route('groups.store') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Name</span>
                <input type="text" name="name" required value="{{ old('name') }}"
                       class="block mt-1 px-3 py-1.5 border rounded w-64">
            </label>
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Max amperes</span>
                <input type="number" name="max_amperes" required min="1" value="{{ old('max_amperes', 200) }}"
                       class="block mt-1 px-3 py-1.5 border rounded w-32">
            </label>
            <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-1.5 rounded text-sm font-medium">
                Create
            </button>
        </form>
    </section>

    <section class="bg-white rounded shadow-sm overflow-hidden">
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-4">Name</th>
                    <th class="py-2 px-4">Budget</th>
                    <th class="py-2 px-4">Chargers</th>
                    <th class="py-2 px-4">Created</th>
                    <th class="py-2 px-4 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($groups as $g)
                    <tr>
                        <td class="py-2 px-4">
                            <a href="{{ route('groups.show', $g->id) }}" class="text-blue-700 hover:underline">{{ $g->name }}</a>
                        </td>
                        <td class="py-2 px-4">{{ $g->max_amperes }} A</td>
                        <td class="py-2 px-4">{{ $g->charger_count }}</td>
                        <td class="py-2 px-4 text-slate-500 text-xs">{{ $g->created_at }}</td>
                        <td class="py-2 px-4 text-right">
                            <form method="POST" action="{{ route('groups.destroy', $g->id) }}" class="inline"
                                  onsubmit="return confirm('Delete group {{ $g->name }} and all its chargers + rules?')">
                                @csrf
                                @method('DELETE')
                                <button class="text-red-700 hover:underline text-xs">delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-4 px-4 text-slate-500">No groups yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</x-layouts.app>
```

- [ ] **Step 5: groups/show.blade.php**

`control-plane/resources/views/groups/show.blade.php`:

```blade
<x-layouts.app :title="'Group: ' . $g->name" :auto-refresh="2">
    <div class="flex items-center justify-between mb-4">
        <div>
            <a href="{{ route('groups.index') }}" class="text-sm text-blue-600 hover:underline">← Groups</a>
            <h1 class="text-2xl font-bold">{{ $g->name }}</h1>
            <div class="text-sm text-slate-500">{{ $g->maxAmperes->value }} A budget · ID {{ $g->id->uuid }}</div>
        </div>
        <a href="{{ route('rules.create', $g->id->uuid) }}"
           class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">
            + Add rule
        </a>
    </div>

    <section class="bg-white rounded shadow-sm p-4 mb-6">
        <h2 class="text-base font-semibold mb-3">Add charger</h2>
        <form method="POST" action="{{ route('chargers.store', $g->id->uuid) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <label>
                <span class="text-xs uppercase text-slate-500">Name</span>
                <input type="text" name="name" required class="block mt-1 px-3 py-1.5 border rounded w-48">
            </label>
            <label>
                <span class="text-xs uppercase text-slate-500">External ID (OCPP)</span>
                <input type="text" name="external_id" required class="block mt-1 px-3 py-1.5 border rounded w-48">
            </label>
            <label>
                <span class="text-xs uppercase text-slate-500">Hardware max (A)</span>
                <input type="number" name="hardware_max_amperes" required min="1" value="32"
                       class="block mt-1 px-3 py-1.5 border rounded w-24">
            </label>
            <label class="flex items-center gap-2 self-end pb-1">
                <input type="checkbox" name="confirmation_required" value="1">
                <span class="text-xs">awaitAck</span>
            </label>
            <button class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-1.5 rounded text-sm font-medium">
                Add charger
            </button>
        </form>
    </section>

    <section class="bg-white rounded shadow-sm overflow-hidden mb-6">
        <h2 class="text-base font-semibold p-4 pb-2">Chargers ({{ count($statuses) }})</h2>
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-4">·</th>
                    <th class="py-2 px-4">Name</th>
                    <th class="py-2 px-4">External</th>
                    <th class="py-2 px-4">HW max</th>
                    <th class="py-2 px-4">Desired</th>
                    <th class="py-2 px-4">Applied</th>
                    <th class="py-2 px-4">Source rule</th>
                    <th class="py-2 px-4">Last error</th>
                    <th class="py-2 px-4">Retry</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($statuses as $s)
                    <tr>
                        <td class="py-2 px-4">
                            <x-partials.drift-dot :desired="$s['desired_amperes']" :applied="$s['applied_amperes']" :error="$s['last_error']"/>
                        </td>
                        <td class="py-2 px-4">{{ $s['row']->name }}</td>
                        <td class="py-2 px-4 font-mono text-xs">{{ $s['row']->external_id }}</td>
                        <td class="py-2 px-4">{{ $s['row']->hardware_max_amperes }}</td>
                        <td class="py-2 px-4">{{ $s['desired_amperes'] ?? '—' }}</td>
                        <td class="py-2 px-4">{{ $s['applied_amperes'] ?? '—' }}</td>
                        <td class="py-2 px-4 font-mono text-xs">
                            @if ($s['source_rule_id'])
                                <a href="{{ route('rules.show', $s['source_rule_id']) }}" class="text-blue-700 hover:underline">{{ substr($s['source_rule_id'], 0, 8) }}…</a>
                            @else
                                <span class="text-slate-400">none</span>
                            @endif
                        </td>
                        <td class="py-2 px-4 text-xs text-red-700">{{ $s['last_error'] ?? '' }}</td>
                        <td class="py-2 px-4">{{ $s['retry_count'] ?: '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="py-4 px-4 text-slate-500">No chargers in this group yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="bg-white rounded shadow-sm overflow-hidden mb-6">
        <h2 class="text-base font-semibold p-4 pb-2">Active rules ({{ count($rules) }})</h2>
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-4">Priority</th>
                    <th class="py-2 px-4">Source</th>
                    <th class="py-2 px-4">Type</th>
                    <th class="py-2 px-4">Status</th>
                    <th class="py-2 px-4">Params</th>
                    <th class="py-2 px-4">Effective until</th>
                    <th class="py-2 px-4 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($rules as $r)
                    <tr>
                        <td class="py-2 px-4 font-mono">{{ $r->priority }}</td>
                        <td class="py-2 px-4">{{ $r->source }}</td>
                        <td class="py-2 px-4">{{ $r->type }}</td>
                        <td class="py-2 px-4">
                            @if ($r->status === 'active')
                                <span class="inline-block px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 text-xs">active</span>
                            @else
                                <span class="inline-block px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-xs">paused</span>
                            @endif
                        </td>
                        <td class="py-2 px-4">
                            <x-partials.rule-params-summary :type="$r->type" :params="json_decode($r->params, true) ?? []"/>
                        </td>
                        <td class="py-2 px-4 text-xs text-slate-500">{{ $r->effective_until }}</td>
                        <td class="py-2 px-4 text-right">
                            <a href="{{ route('rules.show', $r->id) }}" class="text-blue-700 hover:underline text-xs">show</a>
                            ·
                            @if ($r->status === 'active')
                                <form method="POST" action="{{ route('rules.pause', $r->id) }}" class="inline">
                                    @csrf
                                    <button class="text-amber-700 hover:underline text-xs">pause</button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('rules.resume', $r->id) }}" class="inline">
                                    @csrf
                                    <button class="text-emerald-700 hover:underline text-xs">resume</button>
                                </form>
                            @endif
                            ·
                            <form method="POST" action="{{ route('rules.destroy', $r->id) }}" class="inline"
                                  onsubmit="return confirm('Soft-delete this rule?')">
                                @csrf
                                @method('DELETE')
                                <button class="text-red-700 hover:underline text-xs">delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-4 px-4 text-slate-500">No active rules. Click "+ Add rule" above.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</x-layouts.app>
```

- [ ] **Step 6: rule-params-summary partial (forward-declared; used by group show)**

`control-plane/resources/views/partials/rule-params-summary.blade.php`:

```blade
@props(['type', 'params'])
@php
    $short = function ($uuid) {
        return $uuid ? substr($uuid, 0, 8) . '…' : '?';
    };
@endphp
<span class="text-xs">
@switch($type)
    @case('fixed_cap')
    @case('reserve')
        target {{ $short($params['target_charger_id'] ?? null) }} @ {{ $params['amperes'] ?? '?' }}A
        @break
    @case('exclude')
        target {{ $short($params['target_charger_id'] ?? null) }} → 0A
        @break
    @case('even_split')
        distribute remaining
        @break
    @case('scheduled_cap')
        target {{ $short($params['target_charger_id'] ?? null) }} —
        {{ count($params['periods'] ?? []) }} period(s)
        @break
    @default
        {{ json_encode($params) }}
@endswitch
</span>
```

- [ ] **Step 7: Update SmokeTest**

Replace `control-plane/tests/Feature/Ui/SmokeTest.php` with:

```php
<?php

namespace Tests\Feature\Ui;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_loads(): void
    {
        $this->get('/')->assertStatus(200)->assertSee('Dashboard');
    }

    public function test_groups_index_loads_and_create_form_works(): void
    {
        $this->get('/groups')->assertStatus(200)->assertSee('Create group');

        $this->post('/groups', ['name' => 'UI-Test', 'max_amperes' => 200])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_group_show_loads_with_no_chargers(): void
    {
        $g = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('UI-Test', 200));

        $this->get('/groups/' . $g->id->uuid)
            ->assertStatus(200)
            ->assertSee('UI-Test')
            ->assertSee('Add charger')
            ->assertSee('Active rules');
    }

    public function test_create_charger_in_group(): void
    {
        $g = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('UI-Test', 200));

        $this->post('/groups/' . $g->id->uuid . '/chargers', [
            'name'                 => 'C1',
            'external_id'          => 'OCPP-UI-1',
            'hardware_max_amperes' => 32,
        ])->assertRedirect()->assertSessionHas('success');

        $this->get('/groups/' . $g->id->uuid)
            ->assertSee('C1')
            ->assertSee('OCPP-UI-1');
    }
}
```

- [ ] **Step 8: Run + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SmokeTest
git add control-plane/app/Http/Controllers/Ui/GroupsController.php \
        control-plane/app/Http/Controllers/Ui/ChargersController.php \
        control-plane/resources/views/groups/ \
        control-plane/resources/views/partials/drift-dot.blade.php \
        control-plane/resources/views/partials/rule-params-summary.blade.php \
        control-plane/tests/Feature/Ui/SmokeTest.php
git commit -m "feat(ui): add groups index, group show with chargers, charger create"
```

---

# Task 3: Rules UI — create (5 forms), show, edit, lifecycle actions

**Files:**
- Create: `control-plane/app/Http/Controllers/Ui/RulesController.php`
- Create: `control-plane/resources/views/rules/new_fixed_cap.blade.php`
- Create: `control-plane/resources/views/rules/new_reserve.blade.php`
- Create: `control-plane/resources/views/rules/new_exclude.blade.php`
- Create: `control-plane/resources/views/rules/new_even_split.blade.php`
- Create: `control-plane/resources/views/rules/new_scheduled_cap.blade.php`
- Create: `control-plane/resources/views/rules/show.blade.php`
- Create: `control-plane/resources/views/rules/edit.blade.php`
- Create: `control-plane/resources/views/rules/_picker.blade.php` (rule-type picker page when `?type=` not set)
- Modify: `control-plane/tests/Feature/Ui/SmokeTest.php` (add rule cases)

- [ ] **Step 1: RulesController**

`control-plane/app/Http/Controllers/Ui/RulesController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Application\Actions\ResumeRuleAction;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleType;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class RulesController extends Controller
{
    public function create(string $group, Request $request): View
    {
        $type     = $request->query('type');
        $chargers = DB::table('chargers')->where('group_id', $group)->orderBy('name')->get();
        $groupRow = DB::table('groups')->where('id', $group)->first();
        abort_unless($groupRow, 404);

        $view = match ($type) {
            'fixed_cap'      => 'rules.new_fixed_cap',
            'reserve'        => 'rules.new_reserve',
            'exclude'        => 'rules.new_exclude',
            'even_split'     => 'rules.new_even_split',
            'scheduled_cap'  => 'rules.new_scheduled_cap',
            default          => 'rules._picker',
        };
        return view($view, compact('group', 'groupRow', 'chargers'));
    }

    public function store(string $group, Request $request, CreateRuleAction $action): RedirectResponse
    {
        $data = $request->validate([
            'source'   => ['required', 'string', 'max:255'],
            'type'     => ['required', 'string'],
            'priority' => ['required', 'integer'],
        ]);

        $params = $this->extractParams($request, $data['type']);

        $effectiveUntil = $request->filled('effective_until')
            ? CarbonImmutable::parse($request->input('effective_until'))
            : null;

        try {
            $rule = $action->execute(new CreateRuleInput(
                groupId: $group,
                source: $data['source'],
                type: RuleType::from($data['type']),
                priority: (int) $data['priority'],
                params: $params,
                effectiveUntil: $effectiveUntil,
            ));
        } catch (InvalidRuleParamsException $e) {
            return back()->withInput()->withErrors($e->fieldErrors ?: ['params' => $e->getMessage()]);
        }

        return redirect()->route('groups.show', $group)
            ->with('success', "Rule '{$rule->source}' ({$rule->type->value}) created.");
    }

    public function show(string $rule, RuleRepository $rules): View
    {
        $r = $rules->byId(new RuleId($rule));
        return view('rules.show', ['r' => $r]);
    }

    public function edit(string $rule, RuleRepository $rules): View
    {
        $r = $rules->byId(new RuleId($rule));
        $chargers = DB::table('chargers')->where('group_id', $r->groupId->uuid)->orderBy('name')->get();
        return view('rules.edit', compact('r', 'chargers'));
    }

    public function update(string $rule, Request $request, UpdateRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));

        $priority = $request->filled('priority') ? (int) $request->input('priority') : null;
        $params   = $request->has('params_present') ? $this->extractParams($request, $r->type->value) : null;
        $effectiveUntil = $request->filled('effective_until')
            ? CarbonImmutable::parse($request->input('effective_until'))
            : null;

        try {
            $action->execute(new UpdateRuleInput(
                ruleId: $r->id->uuid,
                priority: $priority,
                params: $params,
                effectiveUntil: $effectiveUntil,
            ));
        } catch (InvalidRuleParamsException $e) {
            return back()->withInput()->withErrors($e->fieldErrors ?: ['params' => $e->getMessage()]);
        }

        return redirect()->route('rules.show', $rule)->with('success', 'Rule updated.');
    }

    public function pause(string $rule, PauseRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new PauseRuleInput(ruleId: $rule, by: 'ui', reason: 'paused via UI'));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule paused.');
    }

    public function resume(string $rule, ResumeRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new RuleId($rule));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule resumed.');
    }

    public function destroy(string $rule, SoftDeleteRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new RuleId($rule));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule soft-deleted.');
    }

    /** @return array<string, mixed> */
    private function extractParams(Request $request, string $type): array
    {
        return match ($type) {
            'fixed_cap', 'reserve' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
                'amperes'           => (int) $request->input('amperes', 0),
            ],
            'exclude' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
            ],
            'even_split' => [],
            'scheduled_cap' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
                'periods' => [[
                    'from'    => CarbonImmutable::parse($request->input('period_from'))->toIso8601String(),
                    'to'      => CarbonImmutable::parse($request->input('period_to'))->toIso8601String(),
                    'amperes' => (int) $request->input('period_amperes', 0),
                ]],
            ],
            default => [],
        };
    }
}
```

- [ ] **Step 2: rules/_picker.blade.php** (rule-type chooser)

`control-plane/resources/views/rules/_picker.blade.php`:

```blade
<x-layouts.app :title="'New rule'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New rule for {{ $groupRow->name }}</h1>
    <p class="text-sm text-slate-600 mb-6">Pick a rule type:</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @php
            $opts = [
                'fixed_cap' => ['Fixed cap', 'Charger X capped at N amperes (§4.1)'],
                'reserve'   => ['Reserve', 'Reserve N amperes for charger X (§4.4)'],
                'exclude'   => ['Exclude', 'Charger X must be at 0 A (§4.3)'],
                'even_split'=> ['Even split', 'Distribute remaining group budget evenly (§4.2)'],
                'scheduled_cap' => ['Scheduled cap', 'Time-bounded fixed cap (§4.5)'],
            ];
        @endphp
        @foreach ($opts as $key => $opt)
            <a href="{{ route('rules.create', ['group' => $group, 'type' => $key]) }}"
               class="block bg-white rounded shadow-sm p-4 hover:shadow-md hover:bg-blue-50 transition">
                <div class="font-semibold">{{ $opt[0] }}</div>
                <div class="text-sm text-slate-600 mt-1">{{ $opt[1] }}</div>
            </a>
        @endforeach
    </div>
</x-layouts.app>
```

- [ ] **Step 3: 5 type-specific create forms**

`control-plane/resources/views/rules/new_fixed_cap.blade.php`:

```blade
<x-layouts.app :title="'New fixed cap'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New fixed cap rule</h1>

    <form method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
        @csrf
        <input type="hidden" name="type" value="fixed_cap">
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Source</span>
            <input type="text" name="source" required value="{{ old('source', 'manual-' . substr(uniqid(), -4)) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Priority</span>
            <input type="number" name="priority" required value="{{ old('priority', 800) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Target charger</span>
            <select name="target_charger_id" required class="block w-full mt-1 px-3 py-1.5 border rounded">
                @foreach ($chargers as $c)
                    <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->external_id }})</option>
                @endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Amperes</span>
            <input type="number" name="amperes" required min="0" value="{{ old('amperes', 10) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Effective until <span class="text-slate-400">(optional)</span></span>
            <input type="datetime-local" name="effective_until"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create rule</button>
    </form>
</x-layouts.app>
```

`control-plane/resources/views/rules/new_reserve.blade.php` — identical to `new_fixed_cap.blade.php` except change:
- The `<h1>` to `New reserve rule`
- The hidden `<input name="type">` to `value="reserve"`
- The default priority to `600`

(Copy the entire fixed_cap file and make those three edits.)

`control-plane/resources/views/rules/new_exclude.blade.php`:

```blade
<x-layouts.app :title="'New exclude'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New exclude rule</h1>

    <form method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
        @csrf
        <input type="hidden" name="type" value="exclude">
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Source</span>
            <input type="text" name="source" required value="{{ old('source', 'manual-' . substr(uniqid(), -4)) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Priority</span>
            <input type="number" name="priority" required value="{{ old('priority', 900) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Target charger</span>
            <select name="target_charger_id" required class="block w-full mt-1 px-3 py-1.5 border rounded">
                @foreach ($chargers as $c)
                    <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->external_id }})</option>
                @endforeach
            </select>
        </label>
        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create rule</button>
    </form>
</x-layouts.app>
```

`control-plane/resources/views/rules/new_even_split.blade.php`:

```blade
<x-layouts.app :title="'New even split'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New even-split fallback rule</h1>
    <p class="text-sm text-slate-600 mb-4">Distributes remaining group budget across chargers not claimed by a higher-priority rule. Typically priority 0.</p>

    <form method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
        @csrf
        <input type="hidden" name="type" value="even_split">
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Source</span>
            <input type="text" name="source" required value="{{ old('source', 'fallback') }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Priority</span>
            <input type="number" name="priority" required value="{{ old('priority', 0) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create rule</button>
    </form>
</x-layouts.app>
```

`control-plane/resources/views/rules/new_scheduled_cap.blade.php`:

```blade
<x-layouts.app :title="'New scheduled cap'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New scheduled cap rule</h1>
    <p class="text-sm text-slate-600 mb-4">Cap charger X at N amperes during a time window. UI supports a single period; use the API for multi-period rules.</p>

    <form method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
        @csrf
        <input type="hidden" name="type" value="scheduled_cap">
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Source</span>
            <input type="text" name="source" required value="{{ old('source', 'tariff-' . substr(uniqid(), -4)) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Priority</span>
            <input type="number" name="priority" required value="{{ old('priority', 500) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Target charger</span>
            <select name="target_charger_id" required class="block w-full mt-1 px-3 py-1.5 border rounded">
                @foreach ($chargers as $c)
                    <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->external_id }})</option>
                @endforeach
            </select>
        </label>
        <div class="grid grid-cols-2 gap-3">
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Period from</span>
                <input type="datetime-local" name="period_from" required
                       class="block w-full mt-1 px-3 py-1.5 border rounded">
            </label>
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Period to</span>
                <input type="datetime-local" name="period_to" required
                       class="block w-full mt-1 px-3 py-1.5 border rounded">
            </label>
        </div>
        <label class="block">
            <span class="text-xs uppercase text-slate-500">Period amperes</span>
            <input type="number" name="period_amperes" required min="0" value="{{ old('period_amperes', 5) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>
        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create rule</button>
    </form>
</x-layouts.app>
```

- [ ] **Step 4: rules/show.blade.php**

`control-plane/resources/views/rules/show.blade.php`:

```blade
<x-layouts.app :title="'Rule'">
    <a href="{{ route('groups.show', $r->groupId->uuid) }}" class="text-sm text-blue-600 hover:underline">← back to group</a>
    <h1 class="text-2xl font-bold mb-4">Rule</h1>

    <div class="bg-white rounded shadow-sm p-6 max-w-2xl space-y-2 text-sm">
        @php
            $field = fn($k, $v) => '<div class="flex"><div class="w-40 text-slate-500">' . e($k) . '</div><div class="font-mono">' . e($v) . '</div></div>';
        @endphp
        {!! $field('ID',         $r->id->uuid) !!}
        {!! $field('Group',      $r->groupId->uuid) !!}
        {!! $field('Source',     $r->source) !!}
        {!! $field('Type',       $r->type->value) !!}
        {!! $field('Priority',   $r->priority) !!}
        {!! $field('Status',     $r->status->value) !!}
        {!! $field('Effective from',  $r->effectiveFrom ? $r->effectiveFrom->toIso8601String() : '—') !!}
        {!! $field('Effective until', $r->effectiveUntil ? $r->effectiveUntil->toIso8601String() : '—') !!}
        {!! $field('Superseded at',   $r->supersededAt ? $r->supersededAt->toIso8601String() : '—') !!}
        {!! $field('Paused by',       $r->pausedBy ?? '—') !!}
        {!! $field('Pause reason',    $r->pauseReason ?? '—') !!}
        {!! $field('Created at',      $r->createdAt->toIso8601String()) !!}
        {!! $field('Updated at',      $r->updatedAt->toIso8601String()) !!}

        <div class="pt-3">
            <div class="text-slate-500 text-xs uppercase mb-1">Params</div>
            <pre class="bg-slate-100 p-3 rounded text-xs overflow-auto">{{ json_encode($r->params, JSON_PRETTY_PRINT) }}</pre>
        </div>

        <div class="pt-3 flex gap-3">
            <a href="{{ route('rules.edit', $r->id->uuid) }}"
               class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-1.5 rounded text-sm font-medium">Edit</a>
            @if ($r->status->value === 'active')
                <form method="POST" action="{{ route('rules.pause', $r->id->uuid) }}">
                    @csrf
                    <button class="bg-amber-600 hover:bg-amber-500 text-white px-4 py-1.5 rounded text-sm font-medium">Pause</button>
                </form>
            @else
                <form method="POST" action="{{ route('rules.resume', $r->id->uuid) }}">
                    @csrf
                    <button class="bg-emerald-600 hover:bg-emerald-500 text-white px-4 py-1.5 rounded text-sm font-medium">Resume</button>
                </form>
            @endif
            <form method="POST" action="{{ route('rules.destroy', $r->id->uuid) }}"
                  onsubmit="return confirm('Soft-delete this rule?')">
                @csrf
                @method('DELETE')
                <button class="bg-red-600 hover:bg-red-500 text-white px-4 py-1.5 rounded text-sm font-medium">Soft-delete</button>
            </form>
        </div>
    </div>
</x-layouts.app>
```

- [ ] **Step 5: rules/edit.blade.php**

`control-plane/resources/views/rules/edit.blade.php`:

```blade
<x-layouts.app :title="'Edit rule'">
    <a href="{{ route('rules.show', $r->id->uuid) }}" class="text-sm text-blue-600 hover:underline">← back to rule</a>
    <h1 class="text-2xl font-bold mb-4">Edit rule</h1>

    <form method="POST" action="{{ route('rules.update', $r->id->uuid) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
        @csrf
        @method('PUT')

        <div class="text-sm text-slate-600">
            <strong>Source:</strong> {{ $r->source }} ·
            <strong>Type:</strong> {{ $r->type->value }}
            (cannot change — supersede with a new rule for a different type)
        </div>

        <label class="block">
            <span class="text-xs uppercase text-slate-500">Priority</span>
            <input type="number" name="priority" value="{{ old('priority', $r->priority) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>

        <label class="block">
            <span class="text-xs uppercase text-slate-500">Effective until <span class="text-slate-400">(blank = clear / unchanged depending on prior value)</span></span>
            <input type="datetime-local" name="effective_until"
                   value="{{ $r->effectiveUntil?->format('Y-m-d\TH:i') }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>

        @if (in_array($r->type->value, ['fixed_cap', 'reserve']))
            <input type="hidden" name="params_present" value="1">
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Target charger</span>
                <select name="target_charger_id" class="block w-full mt-1 px-3 py-1.5 border rounded">
                    @foreach ($chargers as $c)
                        <option value="{{ $c->id }}" {{ ($r->params['target_charger_id'] ?? '') === $c->id ? 'selected' : '' }}>
                            {{ $c->name }} ({{ $c->external_id }})
                        </option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Amperes</span>
                <input type="number" name="amperes" min="0" value="{{ $r->params['amperes'] ?? 0 }}"
                       class="block w-full mt-1 px-3 py-1.5 border rounded">
            </label>
        @endif

        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Save</button>
    </form>
</x-layouts.app>
```

- [ ] **Step 6: Update SmokeTest**

Append two methods to `control-plane/tests/Feature/Ui/SmokeTest.php` (inside the class):

```php
    public function test_rule_type_picker_lists_all_types(): void
    {
        $g = $this->app->make(\App\Application\Actions\CreateGroupAction::class)
            ->execute(new \App\Application\Actions\Inputs\CreateGroupInput('UI-Test', 200));

        $resp = $this->get('/groups/' . $g->id->uuid . '/rules/new');
        $resp->assertStatus(200)
             ->assertSee('Fixed cap')
             ->assertSee('Reserve')
             ->assertSee('Exclude')
             ->assertSee('Even split')
             ->assertSee('Scheduled cap');
    }

    public function test_create_fixed_cap_rule_via_ui(): void
    {
        $g = $this->app->make(\App\Application\Actions\CreateGroupAction::class)
            ->execute(new \App\Application\Actions\Inputs\CreateGroupInput('UI-Test', 200));
        $c = $this->app->make(\App\Application\Actions\CreateChargerAction::class)->execute(
            new \App\Application\Actions\Inputs\CreateChargerInput($g->id->uuid, 'C1', 'OCPP-UI-1', 32, false),
        );

        $resp = $this->post('/groups/' . $g->id->uuid . '/rules', [
            'source'             => 'manual',
            'type'               => 'fixed_cap',
            'priority'           => 800,
            'target_charger_id'  => $c->id->uuid,
            'amperes'            => 12,
        ]);
        $resp->assertRedirect()->assertSessionHas('success');

        $this->get('/groups/' . $g->id->uuid)
            ->assertSee('manual')
            ->assertSee('fixed_cap');
    }
```

- [ ] **Step 7: Run + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SmokeTest
git add control-plane/app/Http/Controllers/Ui/RulesController.php \
        control-plane/resources/views/rules/ \
        control-plane/tests/Feature/Ui/SmokeTest.php
git commit -m "feat(ui): add rule create/show/edit/pause/resume/delete views"
```

---

# Task 4: Audit log + System status

**Files:**
- Create: `control-plane/app/Http/Controllers/Ui/AuditController.php`
- Create: `control-plane/app/Http/Controllers/Ui/SystemController.php`
- Create: `control-plane/resources/views/audit.blade.php`
- Create: `control-plane/resources/views/system.blade.php`

- [ ] **Step 1: AuditController**

`control-plane/app/Http/Controllers/Ui/AuditController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class AuditController extends Controller
{
    public function index(): View
    {
        $events = DB::table('audit_events')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        return view('audit', compact('events'));
    }
}
```

- [ ] **Step 2: SystemController**

`control-plane/app/Http/Controllers/Ui/SystemController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SystemController extends Controller
{
    public function index(): View
    {
        $outbox = DB::table('outbox_events')->orderByDesc('id')->limit(50)->get();
        $queue = DB::table('charger_work_queue')->orderByDesc('enqueued_at')->limit(50)->get();
        $scheduled = DB::table('scheduled_reconciles')->orderBy('fire_at')->limit(50)->get();
        $shards = DB::table('shard_leases')->orderBy('shard_id')->get();

        return view('system', compact('outbox', 'queue', 'scheduled', 'shards'));
    }
}
```

- [ ] **Step 3: audit.blade.php**

`control-plane/resources/views/audit.blade.php`:

```blade
<x-layouts.app :title="'Audit'" :auto-refresh="2">
    <h1 class="text-2xl font-bold mb-4">Audit log <span class="text-sm font-normal text-slate-500">(latest 200)</span></h1>

    <table class="w-full bg-white rounded shadow-sm text-sm overflow-hidden">
        <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
            <tr>
                <th class="py-2 px-3">When</th>
                <th class="py-2 px-3">Type</th>
                <th class="py-2 px-3">Charger</th>
                <th class="py-2 px-3">Rule</th>
                <th class="py-2 px-3">Outcome</th>
                <th class="py-2 px-3">Payload</th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @forelse ($events as $e)
                @php $p = is_string($e->payload) ? json_decode($e->payload, true) : $e->payload; @endphp
                <tr>
                    <td class="py-1.5 px-3 text-xs text-slate-500 whitespace-nowrap">{{ $e->occurred_at }}</td>
                    <td class="py-1.5 px-3 text-xs">{{ $e->type }}</td>
                    <td class="py-1.5 px-3 text-xs font-mono">{{ $e->charger_id ? substr($e->charger_id, 0, 8) . '…' : '' }}</td>
                    <td class="py-1.5 px-3 text-xs font-mono">{{ $e->rule_id ? substr($e->rule_id, 0, 8) . '…' : '' }}</td>
                    <td class="py-1.5 px-3">
                        @if (($p['ok'] ?? false) === true)
                            <span class="inline-block px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 text-xs">ok</span>
                        @else
                            <span class="inline-block px-1.5 py-0.5 rounded bg-red-100 text-red-800 text-xs">fail</span>
                        @endif
                    </td>
                    <td class="py-1.5 px-3 text-xs">
                        @if (isset($p['desired']))
                            desired={{ $p['desired'] }}
                            @if (isset($p['applied'])) → applied={{ $p['applied'] }} @endif
                            @if (isset($p['duration'])) <span class="text-slate-400">({{ $p['duration'] }}ms)</span> @endif
                            @if (isset($p['error'])) <span class="text-red-700">{{ $p['error'] }}</span> @endif
                        @else
                            <code class="text-slate-500">{{ json_encode($p) }}</code>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 px-3 text-slate-500">No audit events yet. Create a rule and pump.</td></tr>
            @endforelse
        </tbody>
    </table>
</x-layouts.app>
```

- [ ] **Step 4: system.blade.php**

`control-plane/resources/views/system.blade.php`:

```blade
<x-layouts.app :title="'System'" :auto-refresh="2">
    <h1 class="text-2xl font-bold mb-4">System state</h1>

    <details class="bg-white rounded shadow-sm mb-4" open>
        <summary class="px-4 py-3 cursor-pointer font-semibold">
            Outbox events ({{ count($outbox) }})
        </summary>
        <table class="w-full text-sm border-t">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr><th class="py-2 px-3">ID</th><th class="py-2 px-3">Type</th><th class="py-2 px-3">Group</th><th class="py-2 px-3">Created</th><th class="py-2 px-3">Processed</th></tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($outbox as $e)
                    <tr>
                        <td class="py-1 px-3 font-mono text-xs">{{ $e->id }}</td>
                        <td class="py-1 px-3 text-xs">{{ $e->type }}</td>
                        <td class="py-1 px-3 font-mono text-xs">{{ substr($e->group_id, 0, 8) }}…</td>
                        <td class="py-1 px-3 text-xs text-slate-500">{{ $e->created_at }}</td>
                        <td class="py-1 px-3 text-xs {{ $e->processed_at ? 'text-emerald-700' : 'text-amber-700' }}">
                            {{ $e->processed_at ?: 'pending' }}
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-3 px-3 text-slate-500 text-sm">empty</td></tr>
                @endforelse
            </tbody>
        </table>
    </details>

    <details class="bg-white rounded shadow-sm mb-4" open>
        <summary class="px-4 py-3 cursor-pointer font-semibold">
            Work queue ({{ count($queue) }})
        </summary>
        <table class="w-full text-sm border-t">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-3">Charger</th>
                    <th class="py-2 px-3">Enqueued</th>
                    <th class="py-2 px-3">Claimed</th>
                    <th class="py-2 px-3">Dirty</th>
                    <th class="py-2 px-3">Next attempt</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($queue as $q)
                    <tr>
                        <td class="py-1 px-3 font-mono text-xs">{{ substr($q->charger_id, 0, 8) }}…</td>
                        <td class="py-1 px-3 text-xs text-slate-500">{{ $q->enqueued_at }}</td>
                        <td class="py-1 px-3 text-xs">
                            @if ($q->claimed_at)
                                <span class="text-amber-700">{{ $q->claimed_at }}</span>
                                <div class="text-slate-400 text-[10px]">by {{ $q->claimed_by }}</div>
                            @else
                                <span class="text-slate-400">—</span>
                            @endif
                        </td>
                        <td class="py-1 px-3 text-xs">{{ $q->dirty ? '✓' : '' }}</td>
                        <td class="py-1 px-3 text-xs text-slate-500">{{ $q->next_attempt_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-3 px-3 text-slate-500 text-sm">empty</td></tr>
                @endforelse
            </tbody>
        </table>
    </details>

    <details class="bg-white rounded shadow-sm mb-4">
        <summary class="px-4 py-3 cursor-pointer font-semibold">
            Scheduled reconciles ({{ count($scheduled) }})
        </summary>
        <table class="w-full text-sm border-t">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-3">Fire at</th>
                    <th class="py-2 px-3">Reason</th>
                    <th class="py-2 px-3">Group</th>
                    <th class="py-2 px-3">Rule</th>
                    <th class="py-2 px-3">Fired at</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($scheduled as $s)
                    <tr>
                        <td class="py-1 px-3 text-xs">{{ $s->fire_at }}</td>
                        <td class="py-1 px-3 text-xs">{{ $s->reason }}</td>
                        <td class="py-1 px-3 font-mono text-xs">{{ substr($s->group_id, 0, 8) }}…</td>
                        <td class="py-1 px-3 font-mono text-xs">{{ $s->source_rule_id ? substr($s->source_rule_id, 0, 8) . '…' : '—' }}</td>
                        <td class="py-1 px-3 text-xs {{ $s->fired_at ? 'text-emerald-700' : 'text-amber-700' }}">
                            {{ $s->fired_at ?: 'pending' }}
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-3 px-3 text-slate-500 text-sm">empty</td></tr>
                @endforelse
            </tbody>
        </table>
    </details>

    <details class="bg-white rounded shadow-sm">
        <summary class="px-4 py-3 cursor-pointer font-semibold">
            Shard leases ({{ count($shards) }})
        </summary>
        <table class="w-full text-sm border-t">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-3">Shard</th>
                    <th class="py-2 px-3">Owner pod</th>
                    <th class="py-2 px-3">Expires at</th>
                    <th class="py-2 px-3">Renewed at</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($shards as $sl)
                    <tr>
                        <td class="py-1 px-3 font-mono text-xs">{{ $sl->shard_id }}</td>
                        <td class="py-1 px-3 text-xs">{{ $sl->owner_pod }}</td>
                        <td class="py-1 px-3 text-xs">{{ $sl->expires_at }}</td>
                        <td class="py-1 px-3 text-xs text-slate-500">{{ $sl->renewed_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-3 px-3 text-slate-500 text-sm">No leases (single-pod default).</td></tr>
                @endforelse
            </tbody>
        </table>
    </details>
</x-layouts.app>
```

- [ ] **Step 5: Smoke tests**

Add two tests to `control-plane/tests/Feature/Ui/SmokeTest.php`:

```php
    public function test_audit_page_loads(): void
    {
        $this->get('/audit')->assertStatus(200)->assertSee('Audit log');
    }

    public function test_system_page_loads(): void
    {
        $this->get('/system')->assertStatus(200)->assertSee('System state')->assertSee('Outbox events');
    }
```

- [ ] **Step 6: Run + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SmokeTest
git add control-plane/app/Http/Controllers/Ui/AuditController.php \
        control-plane/app/Http/Controllers/Ui/SystemController.php \
        control-plane/resources/views/audit.blade.php \
        control-plane/resources/views/system.blade.php \
        control-plane/tests/Feature/Ui/SmokeTest.php
git commit -m "feat(ui): add audit log and system status pages"
```

---

# Task 5: Daemon pump controls + Mock-gateway controls

**Files:**
- Create: `control-plane/app/Http/Controllers/Ui/PumpController.php`
- Create: `control-plane/app/Http/Controllers/Ui/GatewayController.php`
- Create: `control-plane/resources/views/gateway.blade.php`

- [ ] **Step 1: PumpController**

`control-plane/app/Http/Controllers/Ui/PumpController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use App\Infrastructure\Audit\BufferedAuditWriter;
use App\Infrastructure\Outbox\OutboxPoller;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use App\Infrastructure\Scheduler\SchedulerSweeper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;

final class PumpController extends Controller
{
    public function pump(
        string $which,
        OutboxPoller $outbox,
        SchedulerSweeper $scheduler,
        ReconcilerWorker $reconciler,
        BufferedAuditWriter $audit,
    ): RedirectResponse {
        $msg = match ($which) {
            'outbox'        => 'outbox ticked: ' . $outbox->tick() . ' rows',
            'scheduler'     => 'scheduler ticked: ' . $scheduler->tick() . ' rows',
            'reconciler'    => 'reconciler ticked: ' . $reconciler->tick() . ' chargers',
            'audit'         => 'audit flushed: ' . $audit->flush() . ' rows',
            'all'           => $this->pumpAll($outbox, $scheduler, $reconciler, $audit),
            'boot-converge' => $this->bootConverge(),
        };

        return back()->with('success', $msg);
    }

    private function pumpAll(
        OutboxPoller $outbox,
        SchedulerSweeper $scheduler,
        ReconcilerWorker $reconciler,
        BufferedAuditWriter $audit,
    ): string {
        $s = $scheduler->tick();
        $o = $outbox->tick();
        $r = $reconciler->tick();
        $a = $audit->flush();
        return "pumped all: scheduler=$s outbox=$o reconciler=$r audit_flushed=$a";
    }

    private function bootConverge(): string
    {
        $exit = Artisan::call('boot:converge');
        return 'boot:converge exit ' . $exit . ' — ' . trim(Artisan::output());
    }
}
```

- [ ] **Step 2: GatewayController**

`control-plane/app/Http/Controllers/Ui/GatewayController.php`:

```php
<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

final class GatewayController extends Controller
{
    private function base(): string
    {
        return (string) config('control_plane.gateway.base_url', 'http://localhost:8081');
    }

    public function show(): View
    {
        try {
            $calls = Http::get($this->base() . '/api/test/calls')->json() ?? [];
        } catch (\Throwable $e) {
            $calls = [];
            session()->flash('error', 'Mock gateway unreachable: ' . $e->getMessage());
        }
        $calls = array_reverse($calls);
        return view('gateway', compact('calls'));
    }

    public function reset(): RedirectResponse
    {
        try {
            Http::post($this->base() . '/api/test/reset')->throw();
            return back()->with('success', 'Mock gateway state cleared.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Reset failed: ' . $e->getMessage());
        }
    }

    public function injectFailure(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'message'             => ['required', 'string'],
            'duration_ms'         => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            Http::post($this->base() . '/api/test/inject-failure', $data)->throw();
            return back()->with('success', "Failure injected for {$data['charger_external_id']}.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Inject failed: ' . $e->getMessage());
        }
    }
}
```

- [ ] **Step 3: gateway.blade.php**

`control-plane/resources/views/gateway.blade.php`:

```blade
<x-layouts.app :title="'Gateway'" :auto-refresh="2">
    <h1 class="text-2xl font-bold mb-4">Mock OCPP gateway</h1>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
        <section class="bg-white rounded shadow-sm p-4">
            <h2 class="text-base font-semibold mb-3">Inject failure (§S9)</h2>
            <form method="POST" action="{{ route('gateway.inject') }}" class="space-y-3">
                @csrf
                <label class="block">
                    <span class="text-xs uppercase text-slate-500">Charger external ID</span>
                    <input type="text" name="charger_external_id" required
                           class="block w-full mt-1 px-3 py-1.5 border rounded">
                </label>
                <label class="block">
                    <span class="text-xs uppercase text-slate-500">Error message</span>
                    <input type="text" name="message" required value="simulated outage"
                           class="block w-full mt-1 px-3 py-1.5 border rounded">
                </label>
                <label class="block">
                    <span class="text-xs uppercase text-slate-500">Duration ms (blank = one-shot)</span>
                    <input type="number" name="duration_ms" min="1"
                           class="block w-full mt-1 px-3 py-1.5 border rounded">
                </label>
                <button class="bg-red-600 hover:bg-red-500 text-white px-4 py-1.5 rounded text-sm font-medium">Inject</button>
            </form>
        </section>

        <section class="bg-white rounded shadow-sm p-4">
            <h2 class="text-base font-semibold mb-3">Reset</h2>
            <p class="text-sm text-slate-600 mb-3">Clears the call log and all injected failures.</p>
            <form method="POST" action="{{ route('gateway.reset') }}">
                @csrf
                <button class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-1.5 rounded text-sm font-medium">Reset gateway state</button>
            </form>
        </section>
    </div>

    <section class="bg-white rounded shadow-sm overflow-hidden">
        <h2 class="text-base font-semibold p-4 pb-2">Recent calls ({{ count($calls) }})</h2>
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-4">At (unix)</th>
                    <th class="py-2 px-4">Charger</th>
                    <th class="py-2 px-4">Amperes</th>
                    <th class="py-2 px-4">awaitAck</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($calls as $c)
                    <tr>
                        <td class="py-1.5 px-4 text-xs text-slate-500">{{ number_format($c['at'], 3) }}</td>
                        <td class="py-1.5 px-4 font-mono text-xs">{{ $c['charger_external_id'] }}</td>
                        <td class="py-1.5 px-4">{{ $c['amperes'] }}</td>
                        <td class="py-1.5 px-4 text-xs">{{ $c['await_ack'] ? 'true' : 'false' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-3 px-4 text-slate-500 text-sm">No calls yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</x-layouts.app>
```

- [ ] **Step 4: Smoke tests**

Add to `control-plane/tests/Feature/Ui/SmokeTest.php`:

```php
    public function test_pump_all_returns_redirect_with_flash(): void
    {
        $resp = $this->post('/pump/all');
        $resp->assertRedirect()->assertSessionHas('success');
    }

    public function test_pump_outbox_returns_redirect(): void
    {
        $this->post('/pump/outbox')->assertRedirect()->assertSessionHas('success');
    }

    public function test_pump_invalid_target_returns_404(): void
    {
        // Route constraint limits the {which} pattern.
        $this->post('/pump/nope')->assertStatus(404);
    }
```

> **Note on the gateway page test**: don't smoke-test `/gateway` here because it makes a real HTTP call to the running mock gateway. Acceptance tests already cover that path.

- [ ] **Step 5: Run + commit**

```bash
cd control-plane && vendor/bin/phpunit --testsuite=Feature --filter=SmokeTest
git add control-plane/app/Http/Controllers/Ui/PumpController.php \
        control-plane/app/Http/Controllers/Ui/GatewayController.php \
        control-plane/resources/views/gateway.blade.php \
        control-plane/tests/Feature/Ui/SmokeTest.php
git commit -m "feat(ui): add daemon pump controls and mock-gateway management"
```

---

# Task 6: Closeout — README + smoke checklist + tag

**Files:**
- Modify: `/Users/sebastian/Development/centerTraffic/README.md`

- [ ] **Step 1: Run all suites**

```bash
cd /Users/sebastian/Development/centerTraffic
make test-unit
make test-feature
make test-acceptance
```

All three must be green. Feature count should grow by ~9 new smoke tests.

- [ ] **Step 2: Manual smoke checklist**

Run from `control-plane/`:

```bash
php artisan serve --port=8000
```

Then in a browser:

1. Open `http://localhost:8000` — see dashboard with zero stats.
2. Navigate to Groups → create a group "Demo" with 200 A budget.
3. On the group page → add a charger "C1" with external ID "OCPP-DEMO-1" and HW max 32.
4. Click "+ Add rule" → "Fixed cap" → fill in `manual`, priority `800`, charger C1, amperes 10. Submit.
5. Click "▶ Pump all daemons" in the navbar. Wait for the page to auto-refresh.
6. Verify charger C1 row shows: green dot, desired=10, applied=10.
7. Navigate to Audit → see one `apply_attempted` row with ok and `desired=10 → applied=10`.
8. Navigate to System → see the outbox event processed, work queue empty.
9. Navigate to Gateway → see one call recorded for `OCPP-DEMO-1` at 10 A.
10. Inject failure for `OCPP-DEMO-1`, then go back to the group, change the rule to amperes=15 via Edit, pump all daemons. Drift dot should turn red briefly until the failure clears.

Document the checklist in the README so future testers can use it.

- [ ] **Step 3: Update README**

Add a new section after the Daemons block:

```markdown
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
```

Also update the Plan status section:

```markdown
- ✅ Plan 1 — Foundation & Domain Core
- ✅ Plan 2 — Persistence, Actions & REST API
- ✅ Plan 3 — Resolution Pipeline & Mock Gateway
- ✅ Plan 4 — Time-Boundary Scheduling & Cold-Start
- ✅ Plan 5 — Horizontal Sharding
- ✅ Plan 6 — Blade Testing UI (this commit)
```

- [ ] **Step 4: Commit + tag**

```bash
cd /Users/sebastian/Development/centerTraffic
git add README.md
git commit -m "docs: mark Plan 6 (Blade Testing UI) complete with manual smoke checklist"
git tag plan-6-complete
git log --oneline plan-5-complete..plan-6-complete | wc -l
```

---

# Self-review

**1. Spec coverage:** every API endpoint Plan 2 exposed has a UI equivalent. Every observable state from Plans 3-5 (outbox, work queue, scheduled, shard leases, audit) is visualized. §S9 (failure isolation) has an interactive injection UI.

**2. Placeholder scan:** none. Every Blade view is complete. Every controller method routes to an existing Action or repository read. No "TODO" left.

**3. Type consistency:**
- Routes use `{group}` and `{rule}` UUIDs everywhere ✔
- Controllers receive the same UUID strings as the API equivalents ✔
- Actions called by UI controllers match exactly what API controllers call ✔
- `<x-layouts.app>` Blade component referenced consistently across all views ✔
- `<x-partials.drift-dot>` and `<x-partials.rule-params-summary>` referenced from `groups/show.blade.php` ✔

**4. Scope:** Plan 6 produces a usable testing UI in 6 tasks, ~12-15 commits. No new business logic. Tailwind+HTMX via CDN means zero build chain. ✔

---

## Notes for the implementing engineer

- **No new business logic anywhere.** UI controllers are thin glue — they validate the request shape, instantiate an existing `Input` DTO, and call an existing `Action`. The only "logic" in the UI is the drift-dot colour computation, which is presentation-only.

- **Why no rule-edit for params on every type**: the edit view only handles `priority`, `effective_until`, and (for fixed_cap/reserve only) the params. Editing exclude / even_split / scheduled_cap params from the UI would balloon the edit form; users can supersede via the create flow instead. The API supports full param updates.

- **The `<x-layouts.app>` Blade component**: Laravel's component shorthand auto-discovers `resources/views/layouts/app.blade.php` and `resources/views/partials/drift-dot.blade.php` etc. No manual class registration needed.

- **Auto-refresh trade-off**: 2 s is fast enough to see daemon progress, slow enough to read. Forms intentionally don't carry `auto-refresh` because typing into an input that resets every 2 s would be infuriating.

- **HTMX is included but used minimally**: only the navbar `Pump all` button could later be upgraded to do an HTMX swap of just the dashboard cards (no full reload). For Plan 6 we use plain form-post-redirect-get; the script tag is there for future polish.

- **Mock-gateway integration uses `config('control_plane.gateway.base_url')`** — the same URL the production HTTP client uses. So the UI works against either localhost dev or docker-compose without changes.

- **Why a `_picker.blade.php` for rule types**: 5 separate forms is the readable way to handle 5 different params shapes. A single dynamic form would need either heavy JS or 5 partial includes that fight each other. The picker landing page is small (~30 lines) and disambiguates the user intent.

- **Pages that auto-refresh**: dashboard, group show, audit, system, gateway. Pages that don't: any form view (groups index, rules create/edit, rule show). The distinction is "am I reading state or entering state".

- **`back()->with('success', …)` everywhere**: the consistent redirect pattern means flash messages always show on the next page load, no matter where the user was. Combined with auto-refresh, the user sees `Rule paused` then the page refreshes and the rule row shows the new status.

- **The plan is intentionally tagged as a separate "Plan 6"** even though it's a UI add-on, so the commit history stays consistent (`plan-N-complete` tags). This is not part of the original 5-plan decomposition the user approved during brainstorming, but the user explicitly requested it after Plan 5.
