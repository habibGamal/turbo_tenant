<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers\src\Models;

use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\ProductOffers\src\Enums\OfferDiscountType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One offer on one product: a percentage or fixed amount off each unit, valid between
 * two optional dates and once the line reaches `min_quantity` units.
 *
 * @property int $id
 * @property int $product_id
 * @property string|null $label
 * @property OfferDiscountType $discount_type
 * @property float $discount_value
 * @property int $min_quantity
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $ends_at
 * @property bool $is_active
 */
final class ProductOfferRule extends Model
{
    protected $fillable = [
        'product_id',
        'label',
        'discount_type',
        'discount_value',
        'min_quantity',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Rules switched on and inside their validity window at $now.
     *
     * @param  Builder<ProductOfferRule>  $query
     * @return Builder<ProductOfferRule>
     */
    public function scopeValidAt(Builder $query, CarbonInterface $now): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function minimumQuantity(): int
    {
        return max(1, (int) $this->min_quantity);
    }

    /**
     * Money off one unit priced at $unitPrice; never more than the unit price.
     */
    public function discountPerUnit(float $unitPrice): float
    {
        $discount = $this->discount_type === OfferDiscountType::Percent
            ? $unitPrice * min(100.0, (float) $this->discount_value) / 100
            : (float) $this->discount_value;

        return round(max(0.0, min($discount, $unitPrice)), 2);
    }

    /**
     * What the customer sees: the admin's label, or one built from the rule itself.
     */
    public function displayLabel(): string
    {
        if (filled($this->label)) {
            return (string) $this->label;
        }

        $value = (float) $this->discount_value;
        $amount = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $text = $this->discount_type === OfferDiscountType::Percent
            ? "خصم {$amount}%"
            : "خصم {$amount} على كل وحدة";

        return $this->minimumQuantity() > 1
            ? "{$text} عند طلب {$this->minimumQuantity()} أو أكثر"
            : $text;
    }

    protected function casts(): array
    {
        return [
            'discount_type' => OfferDiscountType::class,
            'discount_value' => 'float',
            'min_quantity' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
