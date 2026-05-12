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
