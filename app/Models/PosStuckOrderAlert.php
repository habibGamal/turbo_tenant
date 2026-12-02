<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property int $id
 * @property string $tenant_id
 * @property int $order_id
 * @property string $order_number
 * @property \Carbon\CarbonImmutable $alerted_at
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property \Carbon\CarbonImmutable|null $updated_at
 */
final class PosStuckOrderAlert extends Model
{
    use CentralConnection;

    protected $fillable = [
        'tenant_id',
        'order_id',
        'order_number',
        'alerted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'alerted_at' => 'immutable_datetime',
        ];
    }
}
