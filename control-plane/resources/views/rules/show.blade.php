<x-layouts.app :title="'Rule'">
    <a href="{{ route('groups.show', $r->groupId->uuid) }}" class="text-sm text-blue-600 hover:underline">← back to group</a>
    <h1 class="text-2xl font-bold mb-4">Rule</h1>

    <div class="bg-white rounded shadow-sm p-6 max-w-2xl space-y-2 text-sm">
        @php
            $field = fn($k, $v) => '<div class="flex"><div class="w-40 text-slate-500">' . e($k) . '</div><div class="font-mono">' . e($v) . '</div></div>';
        @endphp
        {!! $field('ID',         $r->id->uuid) !!}
        {!! $field('Group',      $r->groupId->uuid) !!}
        {!! $field('Source',     $r->source) !!}
        {!! $field('Type',       $r->type->value) !!}
        {!! $field('Priority',   $r->priority) !!}
        {!! $field('Status',     $r->status->value) !!}
        {!! $field('Effective from',  $r->effectiveFrom ? $r->effectiveFrom->toIso8601String() : '—') !!}
        {!! $field('Effective until', $r->effectiveUntil ? $r->effectiveUntil->toIso8601String() : '—') !!}
        {!! $field('Superseded at',   $r->supersededAt ? $r->supersededAt->toIso8601String() : '—') !!}
        {!! $field('Supersede reason', $r->supersedeReason ?? '—') !!}
        {!! $field('Paused by',       $r->pausedBy ?? '—') !!}
        {!! $field('Pause reason',    $r->pauseReason ?? '—') !!}
        {!! $field('Created at',      $r->createdAt->toIso8601String()) !!}
        {!! $field('Updated at',      $r->updatedAt->toIso8601String()) !!}

        <div class="pt-3">
            <div class="text-slate-500 text-xs uppercase mb-1">Params</div>
            <pre class="bg-slate-100 p-3 rounded text-xs overflow-auto">{{ json_encode($r->params, JSON_PRETTY_PRINT) }}</pre>
        </div>

        <div class="pt-3 flex gap-3">
            <a href="{{ route('rules.edit', $r->id->uuid) }}"
               class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-1.5 rounded text-sm font-medium">Edit</a>
            @if ($r->status->value === 'active')
                <form method="POST" action="{{ route('rules.pause', $r->id->uuid) }}">
                    @csrf
                    <button class="bg-amber-600 hover:bg-amber-500 text-white px-4 py-1.5 rounded text-sm font-medium">Pause</button>
                </form>
            @else
                <form method="POST" action="{{ route('rules.resume', $r->id->uuid) }}">
                    @csrf
                    <button class="bg-emerald-600 hover:bg-emerald-500 text-white px-4 py-1.5 rounded text-sm font-medium">Resume</button>
                </form>
            @endif
            <form method="POST" action="{{ route('rules.destroy', $r->id->uuid) }}"
                  onsubmit="return confirm('Soft-delete this rule?')">
                @csrf
                @method('DELETE')
                <button class="bg-red-600 hover:bg-red-500 text-white px-4 py-1.5 rounded text-sm font-medium">Soft-delete</button>
            </form>
        </div>
    </div>
</x-layouts.app>
