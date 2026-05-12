<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class OutboxEventModel extends Model
{
    protected $table = 'outbox_events';
    public $timestamps = false;     // we control created_at explicitly
    protected $guarded = [];

    protected $casts = [
        'payload'       => 'array',
        'created_at'    => 'datetime',
        'claimed_at'    => 'datetime',
        'processed_at'  => 'datetime',
    ];
}
