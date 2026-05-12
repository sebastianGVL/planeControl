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

    public function test_rule_type_picker_lists_all_types(): void
    {
        $g = $this->app->make(\App\Application\Actions\CreateGroupAction::class)
            ->execute(new \App\Application\Actions\Inputs\CreateGroupInput('UI-Test', 200));

        $resp = $this->get('/groups/' . $g->id->uuid . '/rules/new');
        $resp->assertStatus(200)
             ->assertSee('Fixed cap')
             ->assertSee('Reserve')
             ->assertSee('Exclude')
             ->assertSee('Even split')
             ->assertSee('Scheduled cap');
    }

    public function test_create_fixed_cap_rule_via_ui(): void
    {
        $g = $this->app->make(\App\Application\Actions\CreateGroupAction::class)
            ->execute(new \App\Application\Actions\Inputs\CreateGroupInput('UI-Test', 200));
        $c = $this->app->make(\App\Application\Actions\CreateChargerAction::class)->execute(
            new \App\Application\Actions\Inputs\CreateChargerInput($g->id->uuid, 'C1', 'OCPP-UI-1', 32, false),
        );

        $resp = $this->post('/groups/' . $g->id->uuid . '/rules', [
            'source'             => 'manual',
            'type'               => 'fixed_cap',
            'priority'           => 800,
            'target_charger_id'  => $c->id->uuid,
            'amperes'            => 12,
        ]);
        $resp->assertRedirect()->assertSessionHas('success');

        $this->get('/groups/' . $g->id->uuid)
            ->assertSee('manual')
            ->assertSee('fixed_cap');
    }

    public function test_audit_page_loads(): void
    {
        $this->get('/audit')->assertStatus(200)->assertSee('Audit log');
    }

    public function test_system_page_loads(): void
    {
        $this->get('/system')->assertStatus(200)->assertSee('System state')->assertSee('Outbox events');
    }

    public function test_pump_all_returns_redirect_with_flash(): void
    {
        $resp = $this->post('/pump/all');
        $resp->assertRedirect()->assertSessionHas('success');
    }

    public function test_pump_outbox_returns_redirect(): void
    {
        $this->post('/pump/outbox')->assertRedirect()->assertSessionHas('success');
    }

    public function test_pump_invalid_target_returns_404(): void
    {
        $this->post('/pump/nope')->assertStatus(404);
    }
}
