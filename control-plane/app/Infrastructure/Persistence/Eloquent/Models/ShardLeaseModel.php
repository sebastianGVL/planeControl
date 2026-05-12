<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ShardLeaseModel extends Model
{
    protected $table = 'shard_leases';
    protected $primaryKey = 'shard_id';
    protected $keyType = 'int';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'shard_id'   => 'integer',
        'expires_at' => 'datetime',
        'renewed_at' => 'datetime',
    ];
}
