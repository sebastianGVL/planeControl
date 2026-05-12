<?php

namespace App\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Eloquent model — private to Infrastructure/Persistence/Eloquent.
 * Do NOT reference this class outside that namespace; use GroupRepository instead.
 *
 * @property string $id
 * @property string $name
 * @property int $max_amperes
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
final class GroupModel extends Model
{
    use HasUuids;

    protected $table = 'groups';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
}
