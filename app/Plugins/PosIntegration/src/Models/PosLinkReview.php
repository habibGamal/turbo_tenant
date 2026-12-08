<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Models;

use App\Plugins\LocationsDelivery\src\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An old POS mapping the pos_links data migration could not carry over safely, kept for
 * staff to look at (dashboard widget). The old row stays in its own table.
 *
 * @property string $reason
 * @property string|null $linkable_type
 * @property int|null $linkable_id
 * @property int|null $branch_id
 * @property string $pos_item_id
 * @property string $old_table
 * @property int $old_row_id
 * @property array<string, mixed>|null $details
 * @property \Carbon\CarbonInterface|null $resolved_at
 */
final class PosLinkReview extends Model
{
    public const VARIANT_NOT_OF_PRODUCT = 'variant_not_of_product';

    public const CONFLICTING_EXTRA_MAPPING = 'conflicting_extra_mapping';

    public const CONFLICTING_MAPPING = 'conflicting_mapping';

    public const ORPHAN = 'orphan';

    protected $table = 'pos_link_reviews';

    protected $fillable = [
        'reason',
        'linkable_type',
        'linkable_id',
        'branch_id',
        'pos_item_id',
        'old_table',
        'old_row_id',
        'details',
        'resolved_at',
    ];

    /**
     * Arabic label for a review reason.
     */
    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            self::VARIANT_NOT_OF_PRODUCT => 'الحجم لا يتبع المنتج المربوط به',
            self::CONFLICTING_EXTRA_MAPPING => 'ربط مكرر للإضافة نفسها في الفرع نفسه، واعتُمد ربط آخر',
            self::CONFLICTING_MAPPING => 'ربط مكرر للعنصر نفسه في الفرع نفسه، واعتُمد ربط آخر',
            self::ORPHAN => 'العنصر المربوط لم يعد موجوداً',
            default => $reason,
        };
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    protected function casts(): array
    {
        return [
            'linkable_id' => 'integer',
            'branch_id' => 'integer',
            'old_row_id' => 'integer',
            'details' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
