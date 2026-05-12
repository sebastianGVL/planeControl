<?php

namespace Tests\Feature\Ui;

use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_loads(): void
    {
        $this->get('/')->assertStatus(200)->assertSee('Dashboard');
    }

    public function test_groups_index_loads_and_create_form_works(): void
    {
        $this->get('/groups')->assertStatus(200)->assertSee('Create group');

        $this->post('/groups', ['name' => 'UI-Test', 'max_amperes' => 200])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_group_show_loads_with_no_chargers(): void
    {
        $g = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('UI-Test', 200));

        $this->get('/groups/' . $g->id->uuid)
            ->assertStatus(200)
            ->assertSee('UI-Test')
            ->assertSee('Add charger')
            ->assertSee('Active rules');
    }

    public function test_create_charger_in_group(): void
    {
        $g = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('UI-Test', 200));

        $this->post('/groups/' . $g->id->uuid . '/chargers', [
            'name'                 => 'C1',
            'external_id'          => 'OCPP-UI-1',
            'hardware_max_amperes' => 32,
        ])->assertRedirect()->assertSessionHas('success');

        $this->get('/groups/' . $g->id->uuid)
            ->assertSee('C1')
            ->assertSee('OCPP-UI-1');
    }
}
