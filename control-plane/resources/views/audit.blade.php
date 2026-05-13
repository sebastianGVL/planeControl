<x-layouts.app :title="'Audit'" :auto-refresh="2">
    <h1 class="text-2xl font-bold mb-4">Audit log <span class="text-sm font-normal text-slate-500">(latest 200)</span></h1>

    <table class="w-full bg-white rounded shadow-sm text-sm overflow-hidden">
        <thead class="text-left text-xs uppercase text-slate-500 bg-slate-50">
            <tr>
                <th class="py-2 px-3">When</th>
                <th class="py-2 px-3">Type</th>
                <th class="py-2 px-3">Charger</th>
                <th class="py-2 px-3">Charger-profile</th>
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
                <tr><td colspan="6" class="py-4 px-3 text-slate-500">No audit events yet. Create a charger-profile and pump.</td></tr>
            @endforelse
        </tbody>
    </table>
</x-layouts.app>
