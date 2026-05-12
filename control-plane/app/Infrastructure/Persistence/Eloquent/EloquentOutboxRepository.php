<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\State\OutboxRepository;
use App\Infrastructure\Persistence\Eloquent\Models\OutboxEventModel;
use Carbon\CarbonImmutable;

final class EloquentOutboxRepository implements OutboxRepository
{
    public function publish(string $type, GroupId $groupId, array $payload): void
    {
        // §7.2 invariant: this MUST be called inside the caller's transaction so
        // the outbox row commits atomically with the row(s) it describes.
        OutboxEventModel::query()->insert([
            'type'       => $type,
            'group_id'   => $groupId->uuid,
            'payload'    => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now(),
        ]);
    }
}
