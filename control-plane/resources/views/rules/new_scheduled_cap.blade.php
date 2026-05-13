<x-layouts.app :title="'New scheduled cap'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New scheduled cap charger-profile</h1>
    <p class="text-sm text-slate-600 mb-4">
        Cap charger X at N amperes during a time window. UI supports a single period; use the API for multi-period charger-profiles.
        The pickers below show your <strong>local time</strong> — they're converted to UTC on submit. Server time right now (UTC): <span id="server-now-utc" class="font-mono"></span>.
    </p>

    <form id="scheduled-form" method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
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
                <span class="text-xs uppercase text-slate-500">Period from (local time)</span>
                <input type="datetime-local" id="period_from_local" required
                       class="block w-full mt-1 px-3 py-1.5 border rounded">
                <input type="hidden" name="period_from" id="period_from">
            </label>
            <label class="block">
                <span class="text-xs uppercase text-slate-500">Period to (local time)</span>
                <input type="datetime-local" id="period_to_local" required
                       class="block w-full mt-1 px-3 py-1.5 border rounded">
                <input type="hidden" name="period_to" id="period_to">
            </label>
        </div>

        <div class="flex gap-2 text-xs">
            <button type="button" onclick="quickFill(30, 300)"
                    class="px-2 py-1 bg-slate-200 hover:bg-slate-300 rounded">Quick: now+30s for 5 min</button>
            <button type="button" onclick="quickFill(0, 120)"
                    class="px-2 py-1 bg-slate-200 hover:bg-slate-300 rounded">Quick: now for 2 min</button>
        </div>

        <label class="block">
            <span class="text-xs uppercase text-slate-500">Period amperes</span>
            <input type="number" name="period_amperes" required min="0" value="{{ old('period_amperes', 5) }}"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
        </label>

        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create charger-profile</button>
    </form>

    <script>
        // Render server-time-now (UTC) once on page load so the user can sanity-check.
        document.getElementById('server-now-utc').textContent = new Date().toISOString().slice(0, 19) + 'Z';

        function toLocalInputValue(date) {
            // Format YYYY-MM-DDTHH:MM (no seconds, no tz) — what datetime-local wants.
            const pad = (n) => String(n).padStart(2, '0');
            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
                + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
        }

        function quickFill(startInSeconds, durationSeconds) {
            const now = new Date(Date.now() + startInSeconds * 1000);
            const end = new Date(now.getTime() + durationSeconds * 1000);
            document.getElementById('period_from_local').value = toLocalInputValue(now);
            document.getElementById('period_to_local').value   = toLocalInputValue(end);
        }

        // On submit: convert local-time picker values into UTC ISO 8601 strings.
        document.getElementById('scheduled-form').addEventListener('submit', function () {
            const fromLocal = document.getElementById('period_from_local').value;
            const toLocal   = document.getElementById('period_to_local').value;
            if (fromLocal) document.getElementById('period_from').value = new Date(fromLocal).toISOString();
            if (toLocal)   document.getElementById('period_to').value   = new Date(toLocal).toISOString();
        });
    </script>
</x-layouts.app>
