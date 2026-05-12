<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateGroupRequest;
use App\Http\Resources\GroupResource;
use Illuminate\Http\JsonResponse;

final class GroupsController extends Controller
{
    public function store(CreateGroupRequest $request, CreateGroupAction $action): JsonResponse
    {
        $group = $action->execute($request->toInput());
        return GroupResource::make($group)->response()->setStatusCode(201);
    }

    public function show(string $group, GroupRepository $groups): JsonResponse
    {
        return GroupResource::make($groups->get(new GroupId($group)))->response();
    }

    public function destroy(string $group, GroupRepository $groups): JsonResponse
    {
        // get() throws GroupNotFoundException → 404 via render handler.
        $groups->get(new GroupId($group));
        $groups->delete(new GroupId($group));
        return response()->json(null, 204);
    }
}
