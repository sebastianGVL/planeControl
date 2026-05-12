<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentScheduledReconcileRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentScheduledReconcileRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentScheduledReconcileRepository $repo;
    private GroupId $gid;
    private RuleId $rid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentScheduledReconcileRepository::class);

        // ScheduledReconcileModel has FKs on group_id and source_rule_id — create both.
        $groupRepo = $this->app->make(EloquentGroupRepository::class);
        $ruleRepo  = $this->app->make(EloquentRuleRepository::class);
        $this->gid = GroupId::generate();
        $now = CarbonImmutable::now();
        $groupRepo->save(new Group($this->gid, 'g', new Amperes(100), $now, $now));

        $this->rid = RuleId::generate();
        $rule = new Rule(
            id: $this->rid, groupId: $this->gid, source: 'src',
            type: RuleType::FixedCap, priority: 800, status: RuleStatus::Active,
            params: ['target_charger_id' => '11111111-1111-4111-8111-111111111111', 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null, supersededAt: null,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
        $ruleRepo->supersedeAndInsert($rule);
    }

    public function test_schedule_inserts_row(): void
    {
        $fireAt = CarbonImmutable::parse('2026-05-12T15:00:00+00:00');
        $this->repo->schedule($this->gid, $fireAt, 'rule_expiry', $this->rid);

        $row = DB::table('scheduled_reconciles')->where('group_id', $this->gid->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('rule_expiry', $row->reason);
        $this->assertSame($this->rid->uuid, $row->source_rule_id);
        $this->assertNull($row->fired_at);
    }

    public function test_cancelForRule_removes_unfired_rows_for_that_rule(): void
    {
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHour(), 'r1', $this->rid);
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHours(2), 'r1', $this->rid);
        $this->repo->schedule($this->gid, CarbonImmutable::now()->addHours(3), 'other', null);

        $this->repo->cancelForRule($this->rid);

        $remaining = DB::table('scheduled_reconciles')->whereNull('fired_at')->count();
        $this->assertSame(1, $remaining, 'only the row with source_rule_id NULL should remain');
    }

    public function test_cancelForRule_does_not_remove_fired_rows(): void
    {
        $this->repo->schedule($this->gid, CarbonImmutable::now()->subHour(), 'past', $this->rid);
        DB::table('scheduled_reconciles')
            ->where('group_id', $this->gid->uuid)
            ->update(['fired_at' => CarbonImmutable::now()]);

        $this->repo->cancelForRule($this->rid);

        $totalRows = DB::table('scheduled_reconciles')->count();
        $this->assertSame(1, $totalRows, 'fired rows must be preserved for audit');
    }
}
