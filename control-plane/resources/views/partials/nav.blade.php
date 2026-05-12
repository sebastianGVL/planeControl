<nav class="bg-slate-900 text-slate-100">
    <div class="max-w-7xl mx-auto px-6 py-3 flex items-center gap-6">
        <a href="{{ route('dashboard') }}" class="font-bold text-lg">EV Control Plane</a>
        <a href="{{ route('groups.index') }}" class="hover:text-white {{ request()->is('groups*') ? 'text-white' : 'text-slate-300' }}">Groups</a>
        <a href="{{ route('audit') }}" class="hover:text-white {{ request()->is('audit') ? 'text-white' : 'text-slate-300' }}">Audit</a>
        <a href="{{ route('system') }}" class="hover:text-white {{ request()->is('system') ? 'text-white' : 'text-slate-300' }}">System</a>
        <a href="{{ route('gateway.show') }}" class="hover:text-white {{ request()->is('gateway*') ? 'text-white' : 'text-slate-300' }}">Gateway</a>
        <div class="ml-auto flex items-center gap-2">
            <form method="POST" action="{{ route('pump', 'all') }}">
                @csrf
                <button class="bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 rounded text-sm font-medium">
                    ▶ Pump all daemons
                </button>
            </form>
        </div>
    </div>
</nav>
