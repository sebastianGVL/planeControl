<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

final class GatewayController extends Controller
{
    private function base(): string
    {
        return (string) config('control_plane.gateway.base_url', 'http://localhost:8081');
    }

    public function show(): View
    {
        try {
            $calls = Http::get($this->base() . '/api/test/calls')->json() ?? [];
        } catch (\Throwable $e) {
            $calls = [];
            session()->flash('error', 'Mock gateway unreachable: ' . $e->getMessage());
        }
        $calls = array_reverse($calls);
        return view('gateway', compact('calls'));
    }

    public function reset(): RedirectResponse
    {
        try {
            Http::post($this->base() . '/api/test/reset')->throw();
            return back()->with('success', 'Mock gateway state cleared.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Reset failed: ' . $e->getMessage());
        }
    }

    public function injectFailure(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'message'             => ['required', 'string'],
            'duration_ms'         => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            Http::post($this->base() . '/api/test/inject-failure', $data)->throw();
            return back()->with('success', "Failure injected for {$data['charger_external_id']}.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Inject failed: ' . $e->getMessage());
        }
    }
}
