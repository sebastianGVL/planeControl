<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\ChargerId;
use App\Infrastructure\Persistence\Eloquent\EloquentAppliedStateRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentAppliedStateRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentAppliedStateRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentAppliedStateRepository::class);
    }

    private function makeCharger(): ChargerId
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return $c->id;
    }

    public function test_forCharger_returns_synthetic_never_applied_row(): void
    {
        $cid = $this->makeCharger();
        $row = $this->repo->forCharger($cid);
        $this->assertTrue($cid->equals($row->chargerId));
        $this->assertNull($row->amperes);
        $this->assertNull($row->appliedAt);
        $this->assertSame(0, $row->retryCount);
        $this->assertFalse($row->dirty);
    }

    public function test_markApplied_writes_amperes_and_clears_error(): void
    {
        $cid = $this->makeCharger();
        $when = CarbonImmutable::parse('2026-05-12T15:00:00+00:00');
        DB::table('applied_states')->insert([
            'charger_id'  => $cid->uuid,
            'retry_count' => 3,
            'last_error'  => 'previous failure',
            'dirty'       => true,
        ]);

        $this->repo->markApplied($cid, 15, $when);

        $row = $this->repo->forCharger($cid);
        $this->assertSame(15, $row->amperes);
        $this->assertSame('2026-05-12T15:00:00+00:00', $row->appliedAt->toIso8601String());
        $this->assertSame(0, $row->retryCount);
        $this->assertNull($row->lastError);
        $this->assertFalse($row->dirty);
    }

    public function test_markFailed_increments_retry_count_and_stores_error(): void
    {
        $cid = $this->makeCharger();
        $when = CarbonImmutable::now();

        $this->repo->markFailed($cid, 'connection refused', $when);
        $this->repo->markFailed($cid, 'timeout', $when);

        $row = $this->repo->forCharger($cid);
        $this->assertSame(2, $row->retryCount);
        $this->assertSame('timeout', $row->lastError);
        $this->assertTrue($row->dirty);
    }
}
