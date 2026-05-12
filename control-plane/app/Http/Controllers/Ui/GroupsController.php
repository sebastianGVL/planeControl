<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\DesiredStateRepository;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class GroupsController extends Controller
{
    public function index(): View
    {
        $groups = DB::table('groups')
            ->leftJoin('chargers', 'groups.id', '=', 'chargers.group_id')
            ->groupBy('groups.id', 'groups.name', 'groups.max_amperes', 'groups.created_at')
            ->orderBy('groups.name')
            ->select(
                'groups.*',
                DB::raw('COUNT(chargers.id) AS charger_count'),
            )
            ->get();

        return view('groups.index', compact('groups'));
    }

    public function store(Request $request, CreateGroupAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'max_amperes' => ['required', 'integer', 'min:1'],
        ]);

        $group = $action->execute(new CreateGroupInput(
            name: $data['name'],
            maxAmperes: (int) $data['max_amperes'],
        ));

        return redirect()->route('groups.show', $group->id->uuid)
            ->with('success', "Group '{$group->name}' created.");
    }

    public function show(
        string $group,
        GroupRepository $groups,
        DesiredStateRepository $desired,
        AppliedStateRepository $applied,
    ): View {
        $g = $groups->get(new GroupId($group));

        $chargerRows = DB::table('chargers')
            ->where('group_id', $g->id->uuid)
            ->orderBy('name')
            ->get();

        $statuses = [];
        foreach ($chargerRows as $row) {
            $cid = new \App\Domain\Common\ChargerId($row->id);
            $d = $desired->forCharger($cid);
            $a = $applied->forCharger($cid);
            $statuses[$row->id] = [
                'row'             => $row,
                'desired_amperes' => $d?->amperes->value,
                'applied_amperes' => $a->amperes,
                'source_rule_id'  => $d?->sourceRuleId?->uuid,
                'last_error'      => $a->lastError,
                'retry_count'     => $a->retryCount,
            ];
        }

        $rules = DB::table('rules')
            ->where('group_id', $g->id->uuid)
            ->whereNull('superseded_at')
            ->orderByDesc('priority')
            ->orderByDesc('created_at')
            ->get();

        $finalized = DB::table('rules')
            ->where('group_id', $g->id->uuid)
            ->whereNotNull('superseded_at')
            ->orderByDesc('superseded_at')
            ->limit(10)
            ->get();

        return view('groups.show', compact('g', 'statuses', 'rules', 'finalized'));
    }

    public function destroy(string $group, GroupRepository $groups): RedirectResponse
    {
        $g = $groups->get(new GroupId($group));
        $groups->delete($g->id);

        return redirect()->route('groups.index')
            ->with('success', "Group '{$g->name}' deleted.");
    }
}
