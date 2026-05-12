@props(['desired' => null, 'applied' => null, 'error' => null])
@php
    $color = 'bg-slate-300';
    $label = 'unknown';
    if ($error) {
        $color = 'bg-red-500';
        $label = 'error: ' . $error;
    } elseif ($applied === null) {
        $color = 'bg-amber-400';
        $label = 'never applied';
    } elseif ($applied === $desired) {
        $color = 'bg-emerald-500';
        $label = 'in sync';
    } else {
        $color = 'bg-red-500';
        $label = "drift: applied={$applied} desired={$desired}";
    }
@endphp
<span class="inline-block w-2.5 h-2.5 rounded-full {{ $color }}" title="{{ $label }}"></span>
