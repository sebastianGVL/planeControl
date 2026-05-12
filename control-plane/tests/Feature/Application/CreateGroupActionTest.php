<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\Exceptions\InvalidAmperesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateGroupActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_group_row(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $group = $action->execute(new CreateGroupInput(name: 'PL-1', maxAmperes: 200));

        $this->assertSame('PL-1', $group->name);
        $this->assertSame(200, $group->maxAmperes->value);

        $row = DB::table('groups')->where('id', $group->id->uuid)->first();
        $this->assertNotNull($row);
        $this->assertSame('PL-1', $row->name);
        $this->assertSame(200, (int) $row->max_amperes);
    }

    public function test_rejects_zero_amperes_via_db_check(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $action->execute(new CreateGroupInput(name: 'g', maxAmperes: 0));
    }

    public function test_rejects_negative_amperes_via_value_object(): void
    {
        $action = $this->app->make(CreateGroupAction::class);
        $this->expectException(InvalidAmperesException::class);
        $action->execute(new CreateGroupInput(name: 'g', maxAmperes: -5));
    }
}
