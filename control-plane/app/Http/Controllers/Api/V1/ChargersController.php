<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateChargerAction;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\DesiredStateRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateChargerRequest;
use App\Http\Resources\ChargerResource;
use App\Http\Resources\ChargerStatusResource;
use Illuminate\Http\JsonResponse;

final class ChargersController extends Controller
{
    public function store(string $group, CreateChargerRequest $request, CreateChargerAction $action): JsonResponse
    {
        $charger = $action->execute($request->toInput($group));
        return ChargerResource::make($charger)->response()->setStatusCode(201);
    }

    public function index(
        string $group,
        GroupRepository $groups,
        ChargerRepository $chargers,
        DesiredStateRepository $desired,
        AppliedStateRepository $applied,
    ): JsonResponse {
        $groupId = new GroupId($group);
        $groups->get($groupId);

        $list = $chargers->forGroup($groupId);
        $rows = [];
        foreach ($list as $c) {
            $d = $desired->forCharger($c->id);
            $a = $applied->forCharger($c->id);
            $desiredAmperes = $d?->amperes->value;
            $appliedAmperes = $a->amperes;
            $rows[] = [
                'id'                   => $c->id->uuid,
                'external_id'          => $c->externalId,
                'hardware_max_amperes' => $c->hardwareMax->value,
                'desired_amperes'      => $desiredAmperes,
                'applied_amperes'      => $appliedAmperes,
                'drift'                => $desiredAmperes !== null && $desiredAmperes !== $appliedAmperes,
                'source_rule_id'       => $d?->sourceRuleId?->uuid,
                'last_error'           => $a->lastError,
                'retry_count'          => $a->retryCount,
            ];
        }

        return response()->json(
            array_map(fn($r) => ChargerStatusResource::make($r)->toArray(request()), $rows),
        );
    }
}
