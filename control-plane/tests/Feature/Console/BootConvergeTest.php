<?php

namespace Tests\Feature\Console;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BootConvergeTest extends TestCase
{
    use RefreshDatabase;

    public function test_enqueues_every_charger_in_every_group(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));
        $create = $this->app->make(CreateChargerAction::class);
        $cA = $create->execute(new CreateChargerInput($g1->id->uuid, 'a', 'sn-a', 32, false));
        $cB = $create->execute(new CreateChargerInput($g1->id->uuid, 'b', 'sn-b', 32, false));
        $cC = $create->execute(new CreateChargerInput($g2->id->uuid, 'c', 'sn-c', 32, false));

        DB::table('charger_work_queue')->truncate();

        $exitCode = $this->artisan('boot:converge')->run();
        $this->assertSame(0, $exitCode);

        $uuids = DB::table('charger_work_queue')->pluck('charger_id')->all();
        $this->assertContains($cA->id->uuid, $uuids);
        $this->assertContains($cB->id->uuid, $uuids);
        $this->assertContains($cC->id->uuid, $uuids);
        $this->assertCount(3, $uuids);
    }

    public function test_idempotent_when_chargers_already_queued(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-x', 32, false,
        ));

        $this->artisan('boot:converge')->run();
        $this->artisan('boot:converge')->run();

        $this->assertSame(1, DB::table('charger_work_queue')->count(),
            '§7.3: re-running boot:converge must not duplicate queue rows');
    }
}
