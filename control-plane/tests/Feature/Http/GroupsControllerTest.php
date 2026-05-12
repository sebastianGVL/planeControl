<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GroupsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_creates_group_returns_201_with_resource(): void
    {
        $response = $this->postJson('/api/v1/groups', [
            'name'        => 'PL-1',
            'max_amperes' => 200,
        ]);
        $response->assertStatus(201);
        $response->assertJsonStructure(['id', 'name', 'max_amperes', 'created_at', 'updated_at']);
        $response->assertJsonFragment(['name' => 'PL-1', 'max_amperes' => 200]);

        $this->assertSame(1, DB::table('groups')->count());
    }

    public function test_post_validates_required_fields(): void
    {
        $response = $this->postJson('/api/v1/groups', []);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'max_amperes']);
    }

    public function test_post_rejects_zero_or_negative_amperes(): void
    {
        $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 0])
            ->assertStatus(422);
        $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => -5])
            ->assertStatus(422);
    }

    public function test_get_returns_existing_group(): void
    {
        $created = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 100])
            ->json();

        $response = $this->getJson('/api/v1/groups/' . $created['id']);
        $response->assertStatus(200);
        $response->assertJsonFragment(['name' => 'g']);
    }

    public function test_get_404_when_not_found(): void
    {
        $response = $this->getJson('/api/v1/groups/11111111-1111-4111-8111-111111111111');
        $response->assertStatus(404);
        $response->assertJsonFragment(['error' => 'group_not_found']);
    }

    public function test_delete_removes_group(): void
    {
        $created = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 100])->json();
        $this->deleteJson('/api/v1/groups/' . $created['id'])->assertStatus(204);
        $this->getJson('/api/v1/groups/' . $created['id'])->assertStatus(404);
    }
}
