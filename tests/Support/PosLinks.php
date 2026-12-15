<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Models\PosLink;
use InvalidArgumentException;

/**
 * Test helper: creates pos_links rows from the short column names the POS tests use
 * (product_id / variant_id / extra_option_item_id + branch_id + pos_item_id).
 */
final class PosLinks
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes): PosLink
    {
        $branchId = $attributes['branch_id'] ?? null;
        $ref = $attributes['pos_item_id'] ?? fake()->uuid();

        if (! empty($attributes['extra_option_item_id'])) {
            return self::make(PosLinkType::ExtraItem, (int) $attributes['extra_option_item_id'], $branchId, $ref);
        }

        if (! empty($attributes['variant_id'])) {
            return self::make(PosLinkType::Variant, (int) $attributes['variant_id'], $branchId, $ref);
        }

        if (! empty($attributes['product_id'])) {
            return self::make(PosLinkType::Product, (int) $attributes['product_id'], $branchId, $ref);
        }

        throw new InvalidArgumentException('A POS link needs a product_id, variant_id or extra_option_item_id.');
    }

    /**
     * @param  array<string, mixed>  $attributes  line_type, line_reference_id, branch_id, pos_item_id
     */
    public static function createLine(array $attributes): PosLink
    {
        return self::make(
            (string) $attributes['line_type'],
            (int) $attributes['line_reference_id'],
            $attributes['branch_id'] ?? null,
            (string) $attributes['pos_item_id'],
        );
    }

    private static function make(PosLinkType|string $type, int $id, mixed $branchId, string $ref): PosLink
    {
        return PosLink::factory()->forTarget($type, $id)->forBranch($branchId !== null ? (int) $branchId : null)->create(['pos_item_id' => $ref]);
    }
}
