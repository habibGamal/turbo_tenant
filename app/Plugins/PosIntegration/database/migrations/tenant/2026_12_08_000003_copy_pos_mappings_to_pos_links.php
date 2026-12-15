<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies product_pos_mappings and pos_line_mappings into pos_links.
 *
 * - product row -> `product`; variant row -> `variant` (only when the variant belongs to the
 *   row's product, otherwise skipped and reviewed); extra row -> `extra_item` (one winner per
 *   extra + branch: the add-on form's row without product, else the newest; losers reviewed).
 * - pos_line_mappings rows keep their line_type as linkable_type ('package' stays 'package').
 * - Rows pointing at something that no longer exists are skipped and reviewed (`orphan`).
 * - Rows with the same target AND the same POS item are deduplicated silently.
 *
 * Idempotent: existing pos_links are never overwritten and a review is recorded once per
 * source row and reason. The old tables are kept untouched as read-only history.
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_links') || ! Schema::hasTable('pos_link_reviews')) {
            return;
        }

        DB::transaction(function (): void {
            $candidates = array_merge($this->productRowCandidates(), $this->lineRowCandidates());

            $groups = [];
            foreach ($candidates as $candidate) {
                $groups[$candidate['type'].'|'.$candidate['id'].'|'.($candidate['branch_id'] ?? 0)][] = $candidate;
            }

            foreach ($groups as $group) {
                $this->importGroup($group);
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productRowCandidates(): array
    {
        if (! Schema::hasTable('product_pos_mappings')) {
            return [];
        }

        $variantOwners = Schema::hasTable('product_variants')
            ? DB::table('product_variants')->pluck('product_id', 'id')->all()
            : [];
        $productIds = Schema::hasTable('products') ? DB::table('products')->pluck('id')->flip()->all() : [];
        $extraIds = Schema::hasTable('extra_option_items') ? DB::table('extra_option_items')->pluck('id')->flip()->all() : [];

        $candidates = [];

        foreach (DB::table('product_pos_mappings')->orderBy('id')->get() as $row) {
            $base = [
                'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
                'pos_item_id' => (string) $row->pos_item_id,
                'old_table' => 'product_pos_mappings',
                'old_row_id' => (int) $row->id,
                'product_id' => $row->product_id !== null ? (int) $row->product_id : null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];

            if ($row->extra_option_item_id !== null) {
                $candidate = $base + ['type' => 'extra_item', 'id' => (int) $row->extra_option_item_id];
                if (! isset($extraIds[$candidate['id']])) {
                    $this->review('orphan', $candidate);

                    continue;
                }
                $candidates[] = $candidate;
            } elseif ($row->variant_id !== null) {
                $candidate = $base + ['type' => 'variant', 'id' => (int) $row->variant_id];
                if (! array_key_exists($candidate['id'], $variantOwners)) {
                    $this->review('orphan', $candidate);

                    continue;
                }
                if ($candidate['product_id'] !== null && (int) $variantOwners[$candidate['id']] !== $candidate['product_id']) {
                    $this->review('variant_not_of_product', $candidate, [
                        'row_product_id' => $candidate['product_id'],
                        'variant_product_id' => (int) $variantOwners[$candidate['id']],
                    ]);

                    continue;
                }
                $candidates[] = $candidate;
            } elseif ($row->product_id !== null) {
                $candidate = $base + ['type' => 'product', 'id' => (int) $row->product_id];
                if (! isset($productIds[$candidate['id']])) {
                    $this->review('orphan', $candidate);

                    continue;
                }
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lineRowCandidates(): array
    {
        if (! Schema::hasTable('pos_line_mappings')) {
            return [];
        }

        $packageIds = Schema::hasTable('packages') ? DB::table('packages')->pluck('id')->flip()->all() : null;

        $candidates = [];

        foreach (DB::table('pos_line_mappings')->orderBy('id')->get() as $row) {
            // Every known line_type maps to the same-named linkable_type; unknown ones stay as they are.
            $candidate = [
                'type' => (string) $row->line_type,
                'id' => (int) $row->line_reference_id,
                'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
                'pos_item_id' => (string) $row->pos_item_id,
                'old_table' => 'pos_line_mappings',
                'old_row_id' => (int) $row->id,
                'product_id' => null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ];

            // Packages are soft-deleted, so only a row whose package is gone for good is an orphan.
            if ($candidate['type'] === 'package' && $packageIds !== null && ! isset($packageIds[$candidate['id']])) {
                $this->review('orphan', $candidate);

                continue;
            }

            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $group  candidates for one (type, id, branch)
     */
    private function importGroup(array $group): void
    {
        // Winner: a row made in the add-on form (no product) beats product-scoped ones; then the newest.
        usort($group, static function (array $a, array $b): int {
            $aGeneral = $a['product_id'] === null ? 1 : 0;
            $bGeneral = $b['product_id'] === null ? 1 : 0;

            return [$bGeneral, $b['old_row_id']] <=> [$aGeneral, $a['old_row_id']];
        });

        $winner = array_shift($group);

        $exists = DB::table('pos_links')
            ->where('linkable_type', $winner['type'])
            ->where('linkable_id', $winner['id'])
            ->when(
                $winner['branch_id'] === null,
                fn ($q) => $q->whereNull('branch_id'),
                fn ($q) => $q->where('branch_id', $winner['branch_id'])
            )
            ->exists();

        if (! $exists) {
            DB::table('pos_links')->insert([
                'linkable_type' => $winner['type'],
                'linkable_id' => $winner['id'],
                'branch_id' => $winner['branch_id'],
                'pos_item_id' => $winner['pos_item_id'],
                'created_at' => $winner['created_at'],
                'updated_at' => $winner['updated_at'],
            ]);
        }

        foreach ($group as $loser) {
            if ($loser['pos_item_id'] === $winner['pos_item_id']) {
                continue;
            }

            $this->review(
                $winner['type'] === 'extra_item' ? 'conflicting_extra_mapping' : 'conflicting_mapping',
                $loser,
                [
                    'kept_row_id' => $winner['old_row_id'],
                    'kept_pos_item_id' => $winner['pos_item_id'],
                    'row_product_id' => $loser['product_id'],
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>|null  $details
     */
    private function review(string $reason, array $candidate, ?array $details = null): void
    {
        DB::table('pos_link_reviews')->insertOrIgnore([
            'reason' => $reason,
            'linkable_type' => $candidate['type'],
            'linkable_id' => $candidate['id'],
            'branch_id' => $candidate['branch_id'],
            'pos_item_id' => $candidate['pos_item_id'],
            'old_table' => $candidate['old_table'],
            'old_row_id' => $candidate['old_row_id'],
            'details' => $details !== null ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            'resolved_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
