<x-layouts.app :title="'Group: ' . $g->name">
    <div class="flex items-center justify-between mb-4">
        <div>
            <a href="{{ route('groups.index') }}" class="text-sm text-blue-600 hover:underline">← Groups</a>
            <div class="flex items-center gap-3 mt-1">
                <h1 class="text-2xl font-bold">{{ $g->name }}</h1>
                <span class="inline-flex items-baseline gap-1 px-3 py-1 rounded-md bg-emerald-100 text-emerald-900 border border-emerald-300">
                    <span class="text-xl font-bold tabular-nums">{{ $g->maxAmperes->value }}</span>
                    <span class="text-xs uppercase tracking-wide font-semibold">A budget</span>
                </span>
            </div>
            <div class="text-xs text-slate-400 mt-1 font-mono">ID {{ $g->id->uuid }}</div>
        </div>
        <a href="{{ route('rules.create', $g->id->uuid) }}"
           class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">
            + Add charger-profile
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
                    <th class="py-2 px-4">Source charger-profile</th>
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
        <h2 class="text-base font-semibold p-4 pb-2">Active charger-profiles ({{ count($rules) }})</h2>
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
                                  onsubmit="return confirm('Soft-delete this charger-profile?')">
                                @csrf
                                @method('DELETE')
                                <button class="text-red-700 hover:underline text-xs">delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-4 px-4 text-slate-500">No active charger-profiles. Click "+ Add charger-profile" above.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="bg-white rounded shadow-sm overflow-hidden mb-6">
        <h2 class="text-base font-semibold p-4 pb-2">Recently finalized charger-profiles ({{ count($finalized) }})</h2>
        <table class="w-full text-sm">
            <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
                <tr>
                    <th class="py-2 px-4">Priority</th>
                    <th class="py-2 px-4">Source</th>
                    <th class="py-2 px-4">Type</th>
                    <th class="py-2 px-4">Status</th>
                    <th class="py-2 px-4">Superseded at</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($finalized as $r)
                    <tr>
                        <td class="py-2 px-4 font-mono">{{ $r->priority }}</td>
                        <td class="py-2 px-4">{{ $r->source }}</td>
                        <td class="py-2 px-4">{{ $r->type }}</td>
                        <td class="py-2 px-4">
                            @if ($r->supersede_reason === 'expired')
                                <span class="inline-block px-1.5 py-0.5 rounded bg-slate-200 text-slate-700 text-xs" title="reached natural end-of-life">Finished</span>
                            @else
                                <span class="inline-block px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 text-xs" title="{{ $r->supersede_reason }}">Terminated ({{ $r->supersede_reason ?: 'unknown' }})</span>
                            @endif
                        </td>
                        <td class="py-2 px-4 text-xs text-slate-500">{{ $r->superseded_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-3 px-4 text-slate-500">No finalized charger-profiles yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</x-layouts.app>
