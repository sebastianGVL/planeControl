<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ChargersControllerTest extends TestCase
{
    use RefreshDatabase;

    private function makeGroup(int $maxAmperes = 200): string
    {
        return $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => $maxAmperes])->json('id');
    }

    public function test_post_creates_charger_in_group(): void
    {
        $gid = $this->makeGroup();
        $response = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name'                   => 'C-01',
            'external_id'            => 'OCPP-001',
            'hardware_max_amperes'   => 32,
            'confirmation_required'  => true,
        ]);
        $response->assertStatus(201);
        $response->assertJsonFragment([
            'name' => 'C-01',
            'external_id' => 'OCPP-001',
            'hardware_max_amperes' => 32,
            'confirmation_required' => true,
            'group_id' => $gid,
        ]);
    }

    public function test_post_validates_required_fields(): void
    {
        $gid = $this->makeGroup();
        $response = $this->postJson("/api/v1/groups/$gid/chargers", []);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'external_id', 'hardware_max_amperes', 'confirmation_required']);
    }

    public function test_post_404_when_group_not_found(): void
    {
        $response = $this->postJson('/api/v1/groups/11111111-1111-4111-8111-111111111111/chargers', [
            'name' => 'c', 'external_id' => 'sn', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ]);
        $response->assertStatus(404);
        $response->assertJsonFragment(['error' => 'group_not_found']);
    }

    public function test_post_duplicate_external_id_returns_500_or_constraint_error(): void
    {
        // Duplicate external_id violates a UNIQUE constraint; we don't translate this
        // to a user-facing error in Plan 2. Plan 3+ would add a dedicated handler.
        // For now, just verify the constraint enforces.
        $gid = $this->makeGroup();
        $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'a', 'external_id' => 'dup', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ])->assertStatus(201);

        $response = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'b', 'external_id' => 'dup', 'hardware_max_amperes' => 16, 'confirmation_required' => false,
        ]);
        // QueryException bubbles → 500 in the default handler. Acceptable for Plan 2.
        $this->assertSame(500, $response->status());
    }
}
