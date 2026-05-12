<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ScheduledReconcileModel extends Model
{
    use HasUuids;

    protected $table = 'scheduled_reconciles';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'fire_at'    => 'datetime',
        'claimed_at' => 'datetime',
        'fired_at'   => 'datetime',
    ];
}
