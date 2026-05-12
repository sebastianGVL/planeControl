@props(['value' => null, 'fallback' => '—'])
@php
    if ($value === null || $value === '') {
        $tsText = $fallback;
    } else {
        $tsCarbon = \Carbon\CarbonImmutable::parse($value);
        $tsCs     = str_pad((string) intdiv($tsCarbon->micro, 10000), 2, '0', STR_PAD_LEFT);
        $tsText   = $tsCarbon->format('Y-m-d H:i:s') . '.' . $tsCs;
    }
@endphp
{{ $tsText }}
