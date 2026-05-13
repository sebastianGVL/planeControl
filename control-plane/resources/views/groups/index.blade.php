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
                                  onsubmit="return confirm('Delete group {{ $g->name }} and all its chargers + charger-profiles?')">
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
