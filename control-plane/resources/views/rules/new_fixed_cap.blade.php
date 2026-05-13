<x-layouts.app :title="'New fixed cap'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New fixed cap charger-profile</h1>

    <form id="fixed-cap-form" method="POST" action="{{ route('rules.store', $group) }}" class="bg-white rounded shadow-sm p-6 max-w-xl space-y-4">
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
            <span class="text-xs uppercase text-slate-500">Effective until (local time) <span class="text-slate-400">(optional)</span></span>
            <input type="datetime-local" id="effective_until_local"
                   class="block w-full mt-1 px-3 py-1.5 border rounded">
            <input type="hidden" name="effective_until" id="effective_until">
        </label>
        <button class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded text-sm font-medium">Create charger-profile</button>
    </form>

    <script>
        document.getElementById('fixed-cap-form').addEventListener('submit', function () {
            const v = document.getElementById('effective_until_local').value;
            document.getElementById('effective_until').value = v ? new Date(v).toISOString() : '';
        });
    </script>
</x-layouts.app>
