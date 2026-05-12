<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Application\Actions\ResumeRuleAction;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleType;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class RulesController extends Controller
{
    public function create(string $group, Request $request): View
    {
        $type     = $request->query('type');
        $chargers = DB::table('chargers')->where('group_id', $group)->orderBy('name')->get();
        $groupRow = DB::table('groups')->where('id', $group)->first();
        abort_unless($groupRow, 404);

        $view = match ($type) {
            'fixed_cap'      => 'rules.new_fixed_cap',
            'reserve'        => 'rules.new_reserve',
            'exclude'        => 'rules.new_exclude',
            'even_split'     => 'rules.new_even_split',
            'scheduled_cap'  => 'rules.new_scheduled_cap',
            default          => 'rules._picker',
        };
        return view($view, compact('group', 'groupRow', 'chargers'));
    }

    public function store(string $group, Request $request, CreateRuleAction $action): RedirectResponse
    {
        $data = $request->validate([
            'source'   => ['required', 'string', 'max:255'],
            'type'     => ['required', 'string'],
            'priority' => ['required', 'integer'],
        ]);

        $params = $this->extractParams($request, $data['type']);

        $effectiveUntil = $request->filled('effective_until')
            ? CarbonImmutable::parse($request->input('effective_until'))
            : null;

        try {
            $rule = $action->execute(new CreateRuleInput(
                groupId: $group,
                source: $data['source'],
                type: RuleType::from($data['type']),
                priority: (int) $data['priority'],
                params: $params,
                effectiveUntil: $effectiveUntil,
            ));
        } catch (InvalidRuleParamsException $e) {
            return back()->withInput()->withErrors($e->fieldErrors ?: ['params' => $e->getMessage()]);
        }

        return redirect()->route('groups.show', $group)
            ->with('success', "Rule '{$rule->source}' ({$rule->type->value}) created.");
    }

    public function show(string $rule, RuleRepository $rules): View
    {
        $r = $rules->byId(new RuleId($rule));
        return view('rules.show', ['r' => $r]);
    }

    public function edit(string $rule, RuleRepository $rules): View
    {
        $r = $rules->byId(new RuleId($rule));
        $chargers = DB::table('chargers')->where('group_id', $r->groupId->uuid)->orderBy('name')->get();
        return view('rules.edit', compact('r', 'chargers'));
    }

    public function update(string $rule, Request $request, UpdateRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));

        $priority = $request->filled('priority') ? (int) $request->input('priority') : null;
        $params   = $request->has('params_present') ? $this->extractParams($request, $r->type->value) : null;
        $effectiveUntil = $request->filled('effective_until')
            ? CarbonImmutable::parse($request->input('effective_until'))
            : null;

        try {
            $action->execute(new UpdateRuleInput(
                ruleId: $r->id->uuid,
                priority: $priority,
                params: $params,
                effectiveUntil: $effectiveUntil,
            ));
        } catch (InvalidRuleParamsException $e) {
            return back()->withInput()->withErrors($e->fieldErrors ?: ['params' => $e->getMessage()]);
        }

        return redirect()->route('rules.show', $rule)->with('success', 'Rule updated.');
    }

    public function pause(string $rule, PauseRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new PauseRuleInput(ruleId: $rule, by: 'ui', reason: 'paused via UI'));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule paused.');
    }

    public function resume(string $rule, ResumeRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new RuleId($rule));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule resumed.');
    }

    public function destroy(string $rule, SoftDeleteRuleAction $action, RuleRepository $rules): RedirectResponse
    {
        $r = $rules->byId(new RuleId($rule));
        $action->execute(new RuleId($rule));
        return redirect()->route('groups.show', $r->groupId->uuid)->with('success', 'Rule soft-deleted.');
    }

    /** @return array<string, mixed> */
    private function extractParams(Request $request, string $type): array
    {
        return match ($type) {
            'fixed_cap', 'reserve' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
                'amperes'           => (int) $request->input('amperes', 0),
            ],
            'exclude' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
            ],
            'even_split' => [],
            'scheduled_cap' => [
                'target_charger_id' => (string) $request->input('target_charger_id', ''),
                'periods' => [[
                    'from'    => CarbonImmutable::parse($request->input('period_from'))->toIso8601String(),
                    'to'      => CarbonImmutable::parse($request->input('period_to'))->toIso8601String(),
                    'amperes' => (int) $request->input('period_amperes', 0),
                ]],
            ],
            default => [],
        };
    }
}
