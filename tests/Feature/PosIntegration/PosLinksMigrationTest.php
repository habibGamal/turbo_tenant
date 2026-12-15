<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\ProductVariant;
use App\Plugins\ComboPackages\src\Models\Package;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\Models\PosLink;
use App\Plugins\PosIntegration\src\Models\PosLinkReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The data migration that copies the old product_pos_mappings / pos_line_mappings rows
 * into pos_links (and records what it could not carry over in pos_link_reviews).
 */
function runPosLinksCopy(): void
{
    $migration = require app_path('Plugins/PosIntegration/database/migrations/tenant/2026_12_08_000003_copy_pos_mappings_to_pos_links.php');
    $migration->up();
}

function oldMapping(array $attributes): int
{
    return (int) DB::table('product_pos_mappings')->insertGetId($attributes + [
        'product_id' => null,
        'variant_id' => null,
        'extra_option_item_id' => null,
        'branch_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function oldLine(string $type, int $id, ?int $branchId, string $ref): int
{
    return (int) DB::table('pos_line_mappings')->insertGetId([
        'line_type' => $type,
        'line_reference_id' => $id,
        'branch_id' => $branchId,
        'pos_item_id' => $ref,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

beforeEach(function (): void {
    PosLink::query()->delete();
    PosLinkReview::query()->delete();
    $this->branch = Branch::factory()->create();
});

it('has the unique key that treats the NULL branch as one value', function (): void {
    $product = Product::factory()->create();
    PosLink::factory()->forTarget('product', $product->id)->create(['pos_item_id' => 'A']);

    expect(fn () => PosLink::factory()->forTarget('product', $product->id)->create(['pos_item_id' => 'B']))
        ->toThrow(Illuminate\Database\QueryException::class);

    // A branch row and another type for the same id are different targets.
    PosLink::factory()->forTarget('product', $product->id)->forBranch($this->branch->id)->create();
    PosLink::factory()->forTarget('variant', $product->id)->create();

    expect(PosLink::query()->count())->toBe(3);
});

it('copies product, variant and extra rows and package line rows to their own types', function (): void {
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    $extra = ExtraOptionItem::factory()->create();
    $package = Package::factory()->create();

    oldMapping(['product_id' => $product->id, 'pos_item_id' => 'P-GENERAL']);
    oldMapping(['product_id' => $product->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'P-BRANCH']);
    oldMapping(['product_id' => $product->id, 'variant_id' => $variant->id, 'pos_item_id' => 'V-1']);
    oldMapping(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-1']);
    oldLine('package', $package->id, null, 'PKG-1');

    runPosLinksCopy();

    $links = PosLink::query()->get()->map(fn (PosLink $l): string => "{$l->linkable_type}:{$l->linkable_id}:".($l->branch_id ?? '*').":{$l->pos_item_id}")->all();

    expect($links)->toEqualCanonicalizing([
        "product:{$product->id}:*:P-GENERAL",
        "product:{$product->id}:{$this->branch->id}:P-BRANCH",
        "variant:{$variant->id}:*:V-1",
        "extra_item:{$extra->id}:*:E-1",
        "package:{$package->id}:*:PKG-1",
    ])->and(PosLinkReview::query()->count())->toBe(0);
});

it('keeps an unknown line_type as it is', function (): void {
    oldLine('bundle', 5, null, 'B-1');

    runPosLinksCopy();

    expect(PosLink::query()->where('linkable_type', 'bundle')->where('linkable_id', 5)->value('pos_item_id'))->toBe('B-1');
});

it('copies a variant row whose product matches, or has no product', function (): void {
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    $other = ProductVariant::factory()->create(['product_id' => $product->id]);

    oldMapping(['product_id' => $product->id, 'variant_id' => $variant->id, 'pos_item_id' => 'V-OK']);
    oldMapping(['variant_id' => $other->id, 'pos_item_id' => 'V-NO-PRODUCT']);

    runPosLinksCopy();

    expect(PosLink::query()->where('linkable_type', 'variant')->pluck('pos_item_id', 'linkable_id')->all())
        ->toBe([$variant->id => 'V-OK', $other->id => 'V-NO-PRODUCT'])
        ->and(PosLinkReview::query()->count())->toBe(0);
});

it('skips a variant row that points at a variant of another product and records it for review', function (): void {
    $product = Product::factory()->create();
    $otherProduct = Product::factory()->create();
    $variant = ProductVariant::factory()->create(['product_id' => $otherProduct->id]);

    $rowId = oldMapping(['product_id' => $product->id, 'variant_id' => $variant->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'V-BAD']);

    runPosLinksCopy();

    $review = PosLinkReview::query()->sole();

    expect(PosLink::query()->count())->toBe(0)
        ->and($review->reason)->toBe('variant_not_of_product')
        ->and($review->linkable_type)->toBe('variant')
        ->and($review->linkable_id)->toBe($variant->id)
        ->and($review->branch_id)->toBe($this->branch->id)
        ->and($review->pos_item_id)->toBe('V-BAD')
        ->and($review->old_table)->toBe('product_pos_mappings')
        ->and($review->old_row_id)->toBe($rowId)
        ->and($review->details)->toBe(['row_product_id' => $product->id, 'variant_product_id' => $otherProduct->id])
        ->and($review->resolved_at)->toBeNull();
});

it('prefers the add-on form row (no product) when the same extra and branch have two different links', function (): void {
    $product = Product::factory()->create();
    $extra = ExtraOptionItem::factory()->create();

    // The add-on form row is OLDER than the product form row: it still wins.
    oldMapping(['extra_option_item_id' => $extra->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'E-ADDON']);
    $loserId = oldMapping(['product_id' => $product->id, 'extra_option_item_id' => $extra->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'E-PRODUCT']);

    runPosLinksCopy();

    $review = PosLinkReview::query()->sole();

    expect(PosLink::query()->sole()->pos_item_id)->toBe('E-ADDON')
        ->and($review->reason)->toBe('conflicting_extra_mapping')
        ->and($review->pos_item_id)->toBe('E-PRODUCT')
        ->and($review->old_row_id)->toBe($loserId)
        ->and($review->linkable_type)->toBe('extra_item')
        ->and($review->linkable_id)->toBe($extra->id);
});

it('keeps the newest row when every conflicting extra row was made in a product form', function (): void {
    $productA = Product::factory()->create();
    $productB = Product::factory()->create();
    $extra = ExtraOptionItem::factory()->create();

    $olderId = oldMapping(['product_id' => $productA->id, 'extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-OLD']);
    oldMapping(['product_id' => $productB->id, 'extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-NEW']);

    runPosLinksCopy();

    expect(PosLink::query()->sole()->pos_item_id)->toBe('E-NEW')
        ->and(PosLinkReview::query()->sole()->old_row_id)->toBe($olderId);
});

it('deduplicates rows with the same target and the same POS item without a review', function (): void {
    $productA = Product::factory()->create();
    $productB = Product::factory()->create();
    $extra = ExtraOptionItem::factory()->create();

    oldMapping(['product_id' => $productA->id, 'extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-SAME']);
    oldMapping(['product_id' => $productB->id, 'extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-SAME']);
    oldMapping(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-SAME']);

    runPosLinksCopy();

    expect(PosLink::query()->sole()->pos_item_id)->toBe('E-SAME')
        ->and(PosLinkReview::query()->count())->toBe(0);
});

it('does not mix up extras of different branches', function (): void {
    $extra = ExtraOptionItem::factory()->create();
    $branch2 = Branch::factory()->create();

    oldMapping(['extra_option_item_id' => $extra->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'E-B1']);
    oldMapping(['extra_option_item_id' => $extra->id, 'branch_id' => $branch2->id, 'pos_item_id' => 'E-B2']);
    oldMapping(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-ALL']);

    runPosLinksCopy();

    expect(PosLink::query()->count())->toBe(3)->and(PosLinkReview::query()->count())->toBe(0);
});

it('records rows whose target no longer exists as orphans and does not copy them', function (): void {
    $package = Package::factory()->create();
    $kept = oldLine('package', $package->id, null, 'PKG-OK');
    $gone = oldLine('package', 987654, null, 'PKG-GONE');

    Schema::disableForeignKeyConstraints();
    $orphanProduct = oldMapping(['product_id' => 777001, 'pos_item_id' => 'P-GONE']);
    $orphanVariant = oldMapping(['variant_id' => 777002, 'pos_item_id' => 'V-GONE']);
    $orphanExtra = oldMapping(['extra_option_item_id' => 777003, 'pos_item_id' => 'E-GONE']);
    Schema::enableForeignKeyConstraints();

    runPosLinksCopy();

    expect(PosLink::query()->pluck('pos_item_id')->all())->toBe(['PKG-OK'])
        ->and(PosLinkReview::query()->where('reason', 'orphan')->pluck('old_row_id', 'pos_item_id')->all())->toEqualCanonicalizing([
            'PKG-GONE' => $gone,
            'P-GONE' => $orphanProduct,
            'V-GONE' => $orphanVariant,
            'E-GONE' => $orphanExtra,
        ])
        ->and($kept)->toBeInt();
});

it('is idempotent: a second run adds neither links nor reviews', function (): void {
    $product = Product::factory()->create();
    $extra = ExtraOptionItem::factory()->create();
    oldMapping(['product_id' => $product->id, 'pos_item_id' => 'P-1']);
    oldMapping(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-A']);
    oldMapping(['product_id' => $product->id, 'extra_option_item_id' => $extra->id, 'pos_item_id' => 'E-B']);

    runPosLinksCopy();
    $links = PosLink::query()->count();
    $reviews = PosLinkReview::query()->count();

    runPosLinksCopy();

    expect(PosLink::query()->count())->toBe($links)->and(PosLinkReview::query()->count())->toBe($reviews)
        ->and($links)->toBe(2)->and($reviews)->toBe(1);
});

it('does not overwrite a link staff already made in pos_links', function (): void {
    $product = Product::factory()->create();
    PosLink::factory()->forTarget('product', $product->id)->create(['pos_item_id' => 'NEW']);
    oldMapping(['product_id' => $product->id, 'pos_item_id' => 'OLD']);

    runPosLinksCopy();

    expect(PosLink::query()->sole()->pos_item_id)->toBe('NEW');
});

it('leaves the old tables untouched', function (): void {
    $product = Product::factory()->create();
    oldMapping(['product_id' => $product->id, 'pos_item_id' => 'P-1']);

    runPosLinksCopy();

    expect(DB::table('product_pos_mappings')->count())->toBe(1);
});
