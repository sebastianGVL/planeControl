<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @internal Private to Infrastructure/Persistence/Eloquent. */
final class ChargerModel extends Model
{
    use HasUuids;

    protected $table = 'chargers';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = [
        'confirmation_required' => 'boolean',
        'hardware_max_amperes'  => 'integer',
    ];
}
