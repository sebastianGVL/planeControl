<?php

namespace App\Http\Controllers;

use App\Services\CallLog;
use App\Services\FailureInjector;
use App\Services\LatencyProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SetLimitController extends Controller
{
    public function setLimit(
        Request $request,
        CallLog $log,
        FailureInjector $failures,
        LatencyProfile $latency,
    ): JsonResponse {
        $data = $request->validate([
            'charger_external_id' => ['required', 'string'],
            'amperes'             => ['required', 'integer', 'min:0'],
            'await_ack'           => ['required', 'boolean'],
        ]);

        $log->record($data['charger_external_id'], $data['amperes'], $data['await_ack']);

        $error = $failures->takeIfFailing($data['charger_external_id']);
        if ($error !== null) {
            return response()->json(['error' => $error], 500);
        }

        $duration = $latency->pickDuration($data['await_ack']);
        if ($duration > 0) usleep($duration * 1_000);

        return response()->json([
            'confirmed_amperes' => $data['amperes'],
            'duration_ms'       => $duration,
        ]);
    }
}
