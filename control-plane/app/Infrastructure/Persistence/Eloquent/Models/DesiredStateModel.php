<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class DesiredStateModel extends Model
{
    protected $table = 'desired_states';
    protected $primaryKey = 'charger_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'amperes'    => 'integer',
        'updated_at' => 'datetime',
    ];
}
