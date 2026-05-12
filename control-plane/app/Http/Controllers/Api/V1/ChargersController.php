<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateChargerAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateChargerRequest;
use App\Http\Resources\ChargerResource;
use Illuminate\Http\JsonResponse;

final class ChargersController extends Controller
{
    public function store(string $group, CreateChargerRequest $request, CreateChargerAction $action): JsonResponse
    {
        $charger = $action->execute($request->toInput($group));
        return ChargerResource::make($charger)->response()->setStatusCode(201);
    }
}
