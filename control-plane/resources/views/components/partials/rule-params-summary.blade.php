@props(['type', 'params'])
@php
    $short = function ($uuid) {
        return $uuid ? substr($uuid, 0, 8) . '…' : '?';
    };
@endphp
<span class="text-xs">
@switch($type)
    @case('fixed_cap')
    @case('reserve')
        target {{ $short($params['target_charger_id'] ?? null) }} @ {{ $params['amperes'] ?? '?' }}A
        @break
    @case('exclude')
        target {{ $short($params['target_charger_id'] ?? null) }} → 0A
        @break
    @case('even_split')
        distribute remaining
        @break
    @case('scheduled_cap')
        target {{ $short($params['target_charger_id'] ?? null) }} —
        {{ count($params['periods'] ?? []) }} period(s)
        @break
    @default
        {{ json_encode($params) }}
@endswitch
</span>
