<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change the POS made to a web order after it was accepted (ADR 0001, ADR 0002):
 * a return (full or partial) or an edit of lines or totals on a cash order.
 *
 * @property int $id
 * @property int $order_id
 * @property string $kind
 * @property string $pos_change_id
 * @property string $amount
 * @property array<string, mixed> $payload
 */
final class OrderPosChange extends Model
{
    public const KIND_RETURN = 'return';

    public const KIND_UPDATE = 'update';

    protected $fillable = [
        'order_id',
        'kind',
        'pos_change_id',
        'amount',
        'payload',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payload' => 'array',
        ];
    }
}
