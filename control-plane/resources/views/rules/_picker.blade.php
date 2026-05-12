<x-layouts.app :title="'New rule'">
    <a href="{{ route('groups.show', $group) }}" class="text-sm text-blue-600 hover:underline">← {{ $groupRow->name }}</a>
    <h1 class="text-2xl font-bold mb-4">New rule for {{ $groupRow->name }}</h1>
    <p class="text-sm text-slate-600 mb-6">Pick a rule type:</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @php
            $opts = [
                'fixed_cap' => ['Fixed cap', 'Charger X capped at N amperes (§4.1)'],
                'reserve'   => ['Reserve', 'Reserve N amperes for charger X (§4.4)'],
                'exclude'   => ['Exclude', 'Charger X must be at 0 A (§4.3)'],
                'even_split'=> ['Even split', 'Distribute remaining group budget evenly (§4.2)'],
                'scheduled_cap' => ['Scheduled cap', 'Time-bounded fixed cap (§4.5)'],
            ];
        @endphp
        @foreach ($opts as $key => $opt)
            <a href="{{ route('rules.create', ['group' => $group, 'type' => $key]) }}"
               class="block bg-white rounded shadow-sm p-4 hover:shadow-md hover:bg-blue-50 transition">
                <div class="font-semibold">{{ $opt[0] }}</div>
                <div class="text-sm text-slate-600 mt-1">{{ $opt[1] }}</div>
            </a>
        @endforeach
    </div>
</x-layouts.app>
