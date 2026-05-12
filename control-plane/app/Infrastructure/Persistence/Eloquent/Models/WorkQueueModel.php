<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class WorkQueueModel extends Model
{
    protected $table = 'charger_work_queue';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'enqueued_at'     => 'datetime',
        'claimed_at'      => 'datetime',
        'dirty'           => 'boolean',
        'next_attempt_at' => 'datetime',
    ];
}
