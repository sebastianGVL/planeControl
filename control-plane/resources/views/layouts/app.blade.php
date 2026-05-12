<!doctype html>
<html lang="en" class="bg-slate-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Control Plane' }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/htmx.org@2.0.4"></script>
    @if (!empty($autoRefresh))
        <meta http-equiv="refresh" content="{{ (int) $autoRefresh }}">
    @endif
</head>
<body class="text-slate-800">
    @include('partials.nav')
    <main class="max-w-7xl mx-auto px-6 py-6">
        @include('partials.flash')
        {{ $slot ?? '' }}
        @yield('content')
    </main>
</body>
</html>
