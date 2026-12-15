<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Models;

use App\Plugins\LocationsDelivery\src\Models\Branch;
use Database\Factories\PosLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One link between a website thing (product, variant, add-on item, package) and a POS item,
 * for one branch or, with a NULL branch, for every branch. Read and written through
 * PosLinkRepository.
 *
 * @property string $linkable_type
 * @property int $linkable_id
 * @property int|null $branch_id
 * @property string $pos_item_id
 */
final class PosLink extends Model
{
    /** @use HasFactory<PosLinkFactory> */
    use HasFactory;

    protected $table = 'pos_links';

    protected $fillable = [
        'linkable_type',
        'linkable_id',
        'branch_id',
        'pos_item_id',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    protected static function newFactory(): PosLinkFactory
    {
        return PosLinkFactory::new();
    }

    protected function casts(): array
    {
        return [
            'linkable_id' => 'integer',
            'branch_id' => 'integer',
        ];
    }
}
