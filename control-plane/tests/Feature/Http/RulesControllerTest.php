<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RulesControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{string, string} [groupId, chargerId] */
    private function bootstrap(): array
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 200])->json('id');
        $cid = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'c', 'external_id' => 'sn-' . bin2hex(random_bytes(3)),
            'hardware_max_amperes' => 32, 'confirmation_required' => false,
        ])->json('id');
        return [$gid, $cid];
    }

    public function test_post_creates_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source'   => 'partner-x',
            'type'     => 'fixed_cap',
            'priority' => 800,
            'params'   => ['target_charger_id' => $cid, 'amperes' => 10],
        ]);
        $response->assertStatus(201);
        $response->assertJsonFragment(['source' => 'partner-x', 'priority' => 800, 'status' => 'active']);
    }

    public function test_post_invalid_params_returns_422_with_field_errors(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source'   => 'partner-x',
            'type'     => 'fixed_cap',
            'priority' => 800,
            'params'   => ['target_charger_id' => 'not-a-uuid', 'amperes' => 10],
        ]);
        $response->assertStatus(422);
        $response->assertJsonFragment(['error' => 'invalid_rule_params']);
        $response->assertJsonPath('fields.target_charger_id', 'must be a valid charger UUID');
    }

    public function test_post_unknown_type_returns_422(): void
    {
        [$gid] = $this->bootstrap();
        $response = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'nope', 'priority' => 1, 'params' => [],
        ]);
        $response->assertStatus(422);
    }

    public function test_index_returns_rules_for_optional_group(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's1', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->assertStatus(201);

        $response = $this->getJson("/api/v1/rules?group_id=$gid");
        $response->assertStatus(200);
        $response->assertJsonStructure([['id', 'source', 'priority', 'status']]);
        $body = $response->json();
        $this->assertIsArray($body);
        $this->assertSame(1, count($body));
    }

    public function test_index_excludes_superseded_by_default(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $cid, 'amperes' => 8],
        ]);

        $live = $this->getJson("/api/v1/rules?group_id=$gid")->json();
        $this->assertSame(1, count($live));

        $all = $this->getJson("/api/v1/rules?group_id=$gid&include_superseded=1")->json();
        $this->assertSame(2, count($all));
    }

    public function test_show_returns_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 1,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->getJson("/api/v1/rules/$rid")->assertStatus(200)->assertJsonFragment(['id' => $rid]);
    }

    public function test_patch_updates_rule(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 100,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->patchJson("/api/v1/rules/$rid", ['priority' => 700])
            ->assertStatus(200)
            ->assertJsonFragment(['priority' => 700]);
    }

    public function test_pause_then_resume(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 100,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->postJson("/api/v1/rules/$rid/pause", ['by' => 'ops', 'reason' => 'm'])
            ->assertStatus(200)
            ->assertJsonFragment(['status' => 'paused', 'paused_by' => 'ops']);
        $this->postJson("/api/v1/rules/$rid/resume")
            ->assertStatus(200)
            ->assertJsonFragment(['status' => 'active']);
    }

    public function test_delete_soft_deletes(): void
    {
        [$gid, $cid] = $this->bootstrap();
        $rid = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 1,
            'params' => ['target_charger_id' => $cid, 'amperes' => 5],
        ])->json('id');

        $this->deleteJson("/api/v1/rules/$rid")->assertStatus(204);

        // Show still returns the row (with superseded_at populated).
        $body = $this->getJson("/api/v1/rules/$rid")->assertStatus(200)->json();
        $this->assertNotNull($body['superseded_at']);
    }
}
