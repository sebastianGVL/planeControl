<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class AppliedStateModel extends Model
{
    protected $table = 'applied_states';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'amperes'         => 'integer',
        'applied_at'      => 'datetime',
        'retry_count'     => 'integer',
        'dirty'           => 'boolean',
        'next_attempt_at' => 'datetime',
    ];
}
