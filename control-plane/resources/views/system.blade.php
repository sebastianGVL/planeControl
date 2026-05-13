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
                        <td class="py-1 px-3 text-xs text-slate-500 font-mono"><x-partials.ts :value="$e->created_at"/></td>
                        <td class="py-1 px-3 text-xs font-mono {{ $e->processed_at ? 'text-emerald-700' : 'text-amber-700' }}">
                            @if ($e->processed_at)
                                <x-partials.ts :value="$e->processed_at"/>
                            @else
                                pending
                            @endif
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
                        <td class="py-1 px-3 text-xs text-slate-500 font-mono"><x-partials.ts :value="$q->enqueued_at"/></td>
                        <td class="py-1 px-3 text-xs">
                            @if ($q->claimed_at)
                                <span class="text-amber-700 font-mono"><x-partials.ts :value="$q->claimed_at"/></span>
                                <div class="text-slate-400 text-[10px]">by {{ $q->claimed_by }}</div>
                            @else
                                <span class="text-slate-400">—</span>
                            @endif
                        </td>
                        <td class="py-1 px-3 text-xs">{{ $q->dirty ? '✓' : '' }}</td>
                        <td class="py-1 px-3 text-xs text-slate-500 font-mono"><x-partials.ts :value="$q->next_attempt_at"/></td>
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
                    <th class="py-2 px-3">Charger-profile</th>
                    <th class="py-2 px-3">Fired at</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse ($scheduled as $s)
                    <tr>
                        <td class="py-1 px-3 text-xs font-mono"><x-partials.ts :value="$s->fire_at"/></td>
                        <td class="py-1 px-3 text-xs">{{ $s->reason }}</td>
                        <td class="py-1 px-3 font-mono text-xs">{{ substr($s->group_id, 0, 8) }}…</td>
                        <td class="py-1 px-3 font-mono text-xs">{{ $s->source_rule_id ? substr($s->source_rule_id, 0, 8) . '…' : '—' }}</td>
                        <td class="py-1 px-3 text-xs font-mono {{ $s->fired_at ? 'text-emerald-700' : 'text-amber-700' }}">
                            @if ($s->fired_at)
                                <x-partials.ts :value="$s->fired_at"/>
                            @else
                                pending
                            @endif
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
                        <td class="py-1 px-3 text-xs font-mono"><x-partials.ts :value="$sl->expires_at"/></td>
                        <td class="py-1 px-3 text-xs text-slate-500 font-mono"><x-partials.ts :value="$sl->renewed_at"/></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-3 px-3 text-slate-500 text-sm">No leases (single-pod default).</td></tr>
                @endforelse
            </tbody>
        </table>
    </details>
</x-layouts.app>
