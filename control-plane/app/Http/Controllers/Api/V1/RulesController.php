<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Application\Actions\ResumeRuleAction;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateRuleRequest;
use App\Http\Requests\PauseRuleRequest;
use App\Http\Requests\UpdateRuleRequest;
use App\Http\Resources\RuleResource;
use App\Infrastructure\Persistence\Eloquent\Models\RuleModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RulesController extends Controller
{
    public function store(string $group, CreateRuleRequest $request, CreateRuleAction $action): JsonResponse
    {
        $rule = $action->execute($request->toInput($group));
        return RuleResource::make($rule)->response()->setStatusCode(201);
    }

    public function index(Request $request, RuleRepository $rules): JsonResponse
    {
        // Lightweight index — direct Eloquent query for filtering, then hydrate via repo.
        // This is the one place we touch the Eloquent model from a controller because
        // the read-only listing is shaped by query params, not the domain.
        $query = RuleModel::query();
        if ($request->filled('group_id'))  $query->where('group_id', $request->string('group_id'));
        if ($request->filled('source'))    $query->where('source',   $request->string('source'));
        if ($request->filled('type'))      $query->where('type',     $request->string('type'));
        if ($request->filled('status'))    $query->where('status',   $request->string('status'));
        if (!$request->boolean('include_superseded')) {
            $query->whereNull('superseded_at');
        }
        $query->orderByDesc('created_at')->limit(500);
        $ids = $query->pluck('id')->all();

        $hydrated = array_map(fn(string $id) => $rules->byId(new RuleId($id)), $ids);
        return response()->json([
            'data' => array_map(fn($r) => RuleResource::make($r)->toArray(request()), $hydrated),
        ]);
    }

    public function show(string $rule, RuleRepository $rules): JsonResponse
    {
        return RuleResource::make($rules->byId(new RuleId($rule)))->response();
    }

    public function update(string $rule, UpdateRuleRequest $request, UpdateRuleAction $action): JsonResponse
    {
        $updated = $action->execute($request->toInput($rule));
        return RuleResource::make($updated)->response();
    }

    public function pause(string $rule, PauseRuleRequest $request, PauseRuleAction $action): JsonResponse
    {
        $paused = $action->execute($request->toInput($rule));
        return RuleResource::make($paused)->response();
    }

    public function resume(string $rule, ResumeRuleAction $action): JsonResponse
    {
        return RuleResource::make($action->execute(new RuleId($rule)))->response();
    }

    public function destroy(string $rule, SoftDeleteRuleAction $action): JsonResponse
    {
        $action->execute(new RuleId($rule));
        return response()->json(null, 204);
    }
}
