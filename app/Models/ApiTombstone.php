<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Support\Api\ApiTombstones;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A record the REST API exposed that has since been deleted
 * ({@see ApiTombstones}), listed by GET /api/v1/deletions.
 *
 * @property int $id
 * @property string $resource
 * @property int $resource_id
 * @property string|null $document_number
 * @property Carbon $deleted_at
 */
class ApiTombstone extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'resource_id' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }
}
