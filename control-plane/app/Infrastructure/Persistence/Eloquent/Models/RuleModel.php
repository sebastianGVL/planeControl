<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class RuleModel extends Model
{
    use HasUuids;

    protected $table = 'rules';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];

    protected $casts = [
        'params'           => 'array',
        'priority'         => 'integer',
        'effective_from'   => 'datetime',
        'effective_until'  => 'datetime',
        'superseded_at'    => 'datetime',
        'paused_until'     => 'datetime',
    ];
}
