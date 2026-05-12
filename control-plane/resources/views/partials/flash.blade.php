@if (session('success'))
    <div class="mb-4 px-4 py-3 rounded bg-emerald-100 border border-emerald-300 text-emerald-900">
        {{ session('success') }}
    </div>
@endif
@if (session('error'))
    <div class="mb-4 px-4 py-3 rounded bg-red-100 border border-red-300 text-red-900">
        {{ session('error') }}
    </div>
@endif
@if ($errors->any())
    <div class="mb-4 px-4 py-3 rounded bg-red-100 border border-red-300 text-red-900">
        <ul class="list-disc ml-5">
            @foreach ($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif
