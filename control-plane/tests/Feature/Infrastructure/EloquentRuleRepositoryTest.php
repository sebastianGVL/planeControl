<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentRuleRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentRuleRepository $repo;
    private GroupId $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentRuleRepository::class);
        $groupRepo  = $this->app->make(EloquentGroupRepository::class);
        $this->groupId = GroupId::generate();
        $now = CarbonImmutable::now();
        $groupRepo->save(new Group($this->groupId, 'g', new Amperes(200), $now, $now));
    }

    private function rule(int $priority, string $source, ?CarbonImmutable $now = null, ?RuleId $id = null, RuleStatus $status = RuleStatus::Active): Rule
    {
        $now = $now ?? CarbonImmutable::now();
        return new Rule(
            id: $id ?? RuleId::generate(),
            groupId: $this->groupId,
            source: $source,
            type: RuleType::FixedCap,
            priority: $priority,
            status: $status,
            params: ['target_charger_id' => '11111111-1111-4111-8111-111111111111', 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null,
            supersededAt: null,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }

    public function test_supersedeAndInsert_with_no_existing_returns_zero(): void
    {
        $r = $this->rule(800, 'partner-x');
        $result = $this->repo->supersedeAndInsert($r);
        $this->assertSame(0, $result->supersededCount);
        $this->assertTrue($r->id->equals($this->repo->byId($r->id)->id));
    }

    public function test_supersedeAndInsert_supersedes_prior_active_for_same_source(): void
    {
        $first  = $this->rule(800, 'partner-x', now: CarbonImmutable::parse('2026-05-12T10:00:00+00:00'));
        $second = $this->rule(800, 'partner-x', now: CarbonImmutable::parse('2026-05-12T10:00:05+00:00'));

        $this->repo->supersedeAndInsert($first);
        $result = $this->repo->supersedeAndInsert($second);

        $this->assertSame(1, $result->supersededCount);
        $firstFromDb = $this->repo->byId($first->id);
        $secondFromDb = $this->repo->byId($second->id);
        $this->assertNotNull($firstFromDb->supersededAt);
        $this->assertNull($secondFromDb->supersededAt);
    }

    public function test_supersedeAndInsert_does_not_affect_different_source(): void
    {
        $a = $this->rule(800, 'source-a');
        $b = $this->rule(800, 'source-b');
        $this->repo->supersedeAndInsert($a);
        $result = $this->repo->supersedeAndInsert($b);
        $this->assertSame(0, $result->supersededCount);
        $this->assertNull($this->repo->byId($a->id)->supersededAt);
    }

    public function test_activeForGroup_orders_by_priority_then_created_at(): void
    {
        $t = CarbonImmutable::parse('2026-05-12T10:00:00+00:00');
        $low_old  = $this->rule(100, 's1', now: $t);
        $high_old = $this->rule(900, 's2', now: $t->addSecond());
        $mid_new  = $this->rule(500, 's3', now: $t->addSeconds(10));
        $high_new = $this->rule(900, 's4', now: $t->addSeconds(20));

        $this->repo->supersedeAndInsert($low_old);
        $this->repo->supersedeAndInsert($high_old);
        $this->repo->supersedeAndInsert($mid_new);
        $this->repo->supersedeAndInsert($high_new);

        $list = $this->repo->activeForGroup($this->groupId);
        $sources = array_map(fn($r) => $r->source, $list);
        $this->assertSame(['s4', 's2', 's3', 's1'], $sources,
            'expected DESC priority, then DESC created_at within ties');
    }

    public function test_activeForGroup_includes_paused_rules(): void
    {
        $r = $this->rule(500, 'src', status: RuleStatus::Paused);
        $this->repo->supersedeAndInsert($r);
        $list = $this->repo->activeForGroup($this->groupId);
        $this->assertCount(1, $list);
        $this->assertSame(RuleStatus::Paused, $list[0]->status);
    }

    public function test_activeForGroup_excludes_superseded_rules(): void
    {
        $first  = $this->rule(800, 'src');
        $second = $this->rule(800, 'src', now: CarbonImmutable::now()->addSecond());
        $this->repo->supersedeAndInsert($first);
        $this->repo->supersedeAndInsert($second);

        $list = $this->repo->activeForGroup($this->groupId);
        $this->assertCount(1, $list);
        $this->assertTrue($second->id->equals($list[0]->id));
    }

    public function test_byId_throws_when_missing(): void
    {
        $this->expectException(RuleNotFoundException::class);
        $this->repo->byId(RuleId::generate());
    }

    public function test_setStatus_pauses_and_resumes(): void
    {
        $r = $this->rule(500, 'src');
        $this->repo->supersedeAndInsert($r);

        $now = CarbonImmutable::now();
        $this->repo->setStatus($r->id, RuleStatus::Paused, 'operator-1', 'maintenance', $now->addHour(), $now);
        $paused = $this->repo->byId($r->id);
        $this->assertSame(RuleStatus::Paused, $paused->status);
        $this->assertSame('operator-1', $paused->pausedBy);
        $this->assertSame('maintenance', $paused->pauseReason);

        $this->repo->setStatus($r->id, RuleStatus::Active, null, null, null, $now->addMinute());
        $resumed = $this->repo->byId($r->id);
        $this->assertSame(RuleStatus::Active, $resumed->status);
        $this->assertNull($resumed->pausedBy);
    }

    public function test_softDelete_sets_supersededAt(): void
    {
        $r = $this->rule(500, 'src');
        $this->repo->supersedeAndInsert($r);

        $now = CarbonImmutable::now();
        $this->repo->softDelete($r->id, $now);

        $deleted = $this->repo->byId($r->id);
        $this->assertNotNull($deleted->supersededAt);
        $this->assertSame(0, count($this->repo->activeForGroup($this->groupId)));
    }

    public function test_partial_unique_index_prevents_two_active_for_same_source(): void
    {
        // Insert a raw row, then attempt to insert a second active row directly
        // — the partial unique index must reject it with SQLSTATE 23505.
        $first  = $this->rule(500, 'partner-x');
        DB::table('rules')->insert([
            'id' => $first->id->uuid,
            'group_id' => $first->groupId->uuid,
            'source' => $first->source,
            'type' => $first->type->value,
            'priority' => $first->priority,
            'status' => $first->status->value,
            'params' => json_encode($first->params),
            'created_at' => $first->createdAt,
            'updated_at' => $first->updatedAt,
        ]);

        $duplicate = $this->rule(500, 'partner-x', now: CarbonImmutable::now()->addSecond());

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('rules')->insert([
            'id' => $duplicate->id->uuid,
            'group_id' => $duplicate->groupId->uuid,
            'source' => $duplicate->source,
            'type' => $duplicate->type->value,
            'priority' => $duplicate->priority,
            'status' => $duplicate->status->value,
            'params' => json_encode($duplicate->params),
            'created_at' => $duplicate->createdAt,
            'updated_at' => $duplicate->updatedAt,
        ]);
    }
}
