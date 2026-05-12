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
