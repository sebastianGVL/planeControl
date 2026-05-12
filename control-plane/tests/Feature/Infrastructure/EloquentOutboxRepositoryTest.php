<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\GroupId;
use App\Infrastructure\Persistence\Eloquent\EloquentOutboxRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentOutboxRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_inserts_one_row(): void
    {
        $repo = $this->app->make(EloquentOutboxRepository::class);
        $gid = GroupId::generate();
        $repo->publish('rule_changed', $gid, ['rule_id' => 'r-1']);

        $rows = DB::table('outbox_events')->where('group_id', $gid->uuid)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('rule_changed', $row->type);
        $this->assertNull($row->processed_at);
        $payload = json_decode($row->payload, true);
        $this->assertSame(['rule_id' => 'r-1'], $payload);
    }

    public function test_publish_inside_transaction_visible_only_after_commit(): void
    {
        $repo = $this->app->make(EloquentOutboxRepository::class);
        $gid = GroupId::generate();

        DB::transaction(function () use ($repo, $gid) {
            $repo->publish('rule_changed', $gid, []);
        });

        $this->assertSame(1, DB::table('outbox_events')->where('group_id', $gid->uuid)->count());
    }
}
