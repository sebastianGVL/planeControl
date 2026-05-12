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
