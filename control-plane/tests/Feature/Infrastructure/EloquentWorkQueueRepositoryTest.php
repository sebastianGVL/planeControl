<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\ChargerId;
use App\Infrastructure\Persistence\Eloquent\EloquentWorkQueueRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentWorkQueueRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentWorkQueueRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentWorkQueueRepository::class);
    }

    private function makeCharger(): ChargerId
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return $c->id;
    }

    public function test_enqueueOrMarkDirty_absent_inserts_row(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        $this->assertSame(1, DB::table('charger_work_queue')->count());
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNull($row->claimed_at);
        $this->assertFalse((bool) $row->dirty);
    }

    public function test_enqueueOrMarkDirty_present_unclaimed_is_noop(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);
        $this->repo->enqueueOrMarkDirty($cid);
        $this->repo->enqueueOrMarkDirty($cid);

        $this->assertSame(1, DB::table('charger_work_queue')->count(),
            '§7.3: key in queue at most once');
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertFalse((bool) $row->dirty);
    }

    public function test_enqueueOrMarkDirty_present_claimed_sets_dirty(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->update([
            'claimed_at' => CarbonImmutable::now(),
            'claimed_by' => 'worker-A',
        ]);

        $this->repo->enqueueOrMarkDirty($cid);

        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->claimed_at, 'claimed_at must NOT be cleared');
        $this->assertTrue((bool) $row->dirty, 'dirty bit set so worker re-enqueues');
    }

    public function test_requeueWithDelay_sets_next_attempt_at(): void
    {
        $cid = $this->makeCharger();
        $this->repo->enqueueOrMarkDirty($cid);

        $this->repo->requeueWithDelay($cid, 250);

        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->next_attempt_at);
    }

    public function test_requeueWithDelay_creates_row_when_absent(): void
    {
        $cid = $this->makeCharger();
        $this->repo->requeueWithDelay($cid, 500);

        $this->assertSame(1, DB::table('charger_work_queue')->count());
        $row = DB::table('charger_work_queue')->where('charger_id', $cid->uuid)->first();
        $this->assertNotNull($row->next_attempt_at);
    }
}
