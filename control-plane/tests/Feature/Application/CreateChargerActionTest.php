<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Group\GroupNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateChargerActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_charger_in_existing_group(): void
    {
        $group = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('g', 200));
        $action = $this->app->make(CreateChargerAction::class);

        $charger = $action->execute(new CreateChargerInput(
            groupId: $group->id->uuid,
            name: 'C-01',
            externalId: 'OCPP-001',
            hardwareMaxAmperes: 32,
            confirmationRequired: true,
        ));

        $this->assertTrue($group->id->equals($charger->groupId));
        $this->assertSame(32, $charger->hardwareMax->value);
        $this->assertTrue($charger->confirmationRequired);

        $row = DB::table('chargers')->where('id', $charger->id->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('OCPP-001', $row->external_id);
    }

    public function test_rejects_when_group_does_not_exist(): void
    {
        $action = $this->app->make(CreateChargerAction::class);
        $this->expectException(GroupNotFoundException::class);
        $action->execute(new CreateChargerInput(
            groupId: '11111111-1111-4111-8111-111111111111',
            name: 'C', externalId: 'sn', hardwareMaxAmperes: 16, confirmationRequired: false,
        ));
    }

    public function test_rejects_duplicate_external_id(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $action = $this->app->make(CreateChargerAction::class);
        $action->execute(new CreateChargerInput($group->id->uuid, 'a', 'dup', 16, false));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $action->execute(new CreateChargerInput($group->id->uuid, 'b', 'dup', 16, false));
    }
}
