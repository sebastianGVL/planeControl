<?php

namespace App\Http\Controllers;

use App\Services\CallLog;
use App\Services\FailureInjector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TestController extends Controller
{
    public function calls(CallLog $log): JsonResponse
    {
        return response()->json($log->all());
    }

    public function injectFailure(Request $request, FailureInjector $injector): JsonResponse
    {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'message'             => ['required', 'string'],
            'duration_ms'         => ['nullable', 'integer', 'min:1'],
        ]);
        if (isset($data['duration_ms'])) {
            $injector->failUntil(
                $data['charger_external_id'],
                $data['message'],
                microtime(true) + ($data['duration_ms'] / 1000),
            );
        } else {
            $injector->fail($data['charger_external_id'], $data['message']);
        }
        return response()->json(['ok' => true]);
    }

    public function reset(CallLog $log, FailureInjector $injector): JsonResponse
    {
        $log->clear();
        $injector->clear();
        return response()->json(['ok' => true]);
    }
}
