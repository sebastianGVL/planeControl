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
        {!! $card('Active charger-profiles',$stats['active_rules']) !!}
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
                        <tr><td colspan="4" class="py-2 text-slate-500 text-sm">No audit events yet — create a charger-profile and pump.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</x-layouts.app>
