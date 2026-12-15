<?php

declare(strict_types=1);

use App\Models\User;
use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\ProductVariant;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Widgets\PosLinkReviewsTable;
use App\Plugins\PosIntegration\src\Models\PosLink;
use App\Plugins\PosIntegration\src\Models\PosLinkReview;
use App\Plugins\PosIntegration\src\Services\PosLinkChecker;
use App\Plugins\PosIntegration\src\Services\PosLinkRepository;
use Tests\Support\PosLinks;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    $this->links = app(PosLinkRepository::class);
    $this->branch = Branch::factory()->create();
    $this->other = Branch::factory()->create();
});

describe('PosLinkRepository resolution', function (): void {
    it('resolves the branch link first, then the general link, and only general with no branch', function (): void {
        $product = Product::factory()->create();
        $this->links->set(PosLinkType::Product, $product->id, null, 'GENERAL');
        $this->links->set(PosLinkType::Product, $product->id, $this->branch->id, 'BRANCH');

        expect($this->links->resolveRef(PosLinkType::Product, $product->id, $this->branch->id))->toBe('BRANCH')
            ->and($this->links->resolveRef(PosLinkType::Product, $product->id, $this->other->id))->toBe('GENERAL')
            ->and($this->links->resolveRef(PosLinkType::Product, $product->id, null))->toBe('GENERAL');
    });

    it('does not resolve a link of another branch or another type', function (): void {
        $product = Product::factory()->create();
        $this->links->set(PosLinkType::Product, $product->id, $this->other->id, 'OTHER-BRANCH');
        $this->links->set(PosLinkType::Variant, $product->id, null, 'SAME-ID-VARIANT');

        expect($this->links->resolveRef(PosLinkType::Product, $product->id, $this->branch->id))->toBeNull()
            ->and($this->links->resolveRef(PosLinkType::Product, $product->id, null))->toBeNull();
    });

    it('loads refs for many targets in one query', function (): void {
        $products = Product::factory()->count(3)->create();
        foreach ($products as $product) {
            $this->links->set(PosLinkType::Product, $product->id, null, 'G-'.$product->id);
        }
        $this->links->set(PosLinkType::Product, $products[0]->id, $this->branch->id, 'B-'.$products[0]->id);

        DB::enableQueryLog();
        $refs = $this->links->refsForBranch(PosLinkType::Product, $products->pluck('id')->all(), $this->branch->id);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($refs)->toBe([
            $products[0]->id => 'B-'.$products[0]->id,
            $products[1]->id => 'G-'.$products[1]->id,
            $products[2]->id => 'G-'.$products[2]->id,
        ])->and($queries)->toBe(1);
    });

    it('set() updates in place, deletes on an empty ref and never creates a second row for a NULL branch', function (): void {
        $product = Product::factory()->create();

        $this->links->set(PosLinkType::Product, $product->id, null, 'ONE');
        $this->links->set(PosLinkType::Product, $product->id, null, 'TWO');

        expect(PosLink::query()->count())->toBe(1)
            ->and($this->links->resolveRef(PosLinkType::Product, $product->id, null))->toBe('TWO');

        $this->links->set(PosLinkType::Product, $product->id, null, '  ');

        expect(PosLink::query()->count())->toBe(0);
    });

    it('replaceForTarget() keeps the given rows and removes the rest', function (): void {
        $this->links->set('package', 9, $this->branch->id, 'OLD-B');
        $this->links->set('package', 9, null, 'OLD-ALL');

        $this->links->replaceForTarget('package', 9, [
            ['branch_id' => $this->other->id, 'pos_item_id' => 'NEW-O'],
            ['branch_id' => null, 'pos_item_id' => 'NEW-ALL'],
        ]);

        expect($this->links->forTarget('package', 9)->pluck('pos_item_id')->all())->toEqualCanonicalizing(['NEW-O', 'NEW-ALL']);
    });
});

describe('POS link ownership', function (): void {
    it('uses the same ref for an add-on on every product (add-on links have no product scope)', function (): void {
        $extra = ExtraOptionItem::factory()->create();
        $this->links->set(PosLinkType::ExtraItem, $extra->id, null, 'CHEESE');

        $columns = Schema::getColumnListing('pos_links');

        expect($columns)->not->toContain('product_id')
            ->and($this->links->resolveRef(PosLinkType::ExtraItem, $extra->id, $this->branch->id))->toBe('CHEESE');
    });

    it('exposes typed relations on the catalog models and fills linkable_type through them', function (): void {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $extra = ExtraOptionItem::factory()->create();
        PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'P']);
        PosLinks::create(['variant_id' => $variant->id, 'pos_item_id' => 'V']);
        PosLinks::create(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E']);

        expect($product->posMappings()->pluck('pos_item_id')->all())->toBe(['P'])
            ->and($variant->posMappings()->pluck('pos_item_id')->all())->toBe(['V'])
            ->and($extra->posMappings()->pluck('pos_item_id')->all())->toBe(['E'])
            ->and($this->branch->posMappings()->count())->toBe(0);
    });

    it('deletes the links of a product, variant or add-on item when it is deleted', function (): void {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $extra = ExtraOptionItem::factory()->create();
        $keep = Product::factory()->create();
        PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'P']);
        PosLinks::create(['product_id' => $product->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'PB']);
        PosLinks::create(['variant_id' => $variant->id, 'pos_item_id' => 'V']);
        PosLinks::create(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'E']);
        PosLinks::create(['product_id' => $keep->id, 'pos_item_id' => 'KEEP']);

        $variant->delete();
        $extra->delete();
        $product->delete();

        expect(PosLink::query()->pluck('pos_item_id')->all())->toBe(['KEEP']);
    });
});

describe('PosLinkChecker', function (): void {
    it('is enforced only once some product is linked', function (): void {
        expect(app(PosLinkChecker::class)->isEnforced())->toBeFalse();

        PosLinks::create(['product_id' => Product::factory()->create()->id, 'pos_item_id' => 'X']);

        expect((new PosLinkChecker($this->links))->isEnforced())->toBeTrue();
    });

    it('treats a variant link or the product link as linked, per branch', function (): void {
        $checker = new PosLinkChecker($this->links);
        $product = Product::factory()->create();
        $variantA = ProductVariant::factory()->create(['product_id' => $product->id]);
        $variantB = ProductVariant::factory()->create(['product_id' => $product->id]);
        PosLinks::create(['variant_id' => $variantA->id, 'branch_id' => $this->branch->id, 'pos_item_id' => 'VA']);

        expect($checker->isProductLinked($product->id, $variantA->id, $this->branch->id))->toBeTrue()
            ->and($checker->isProductLinked($product->id, $variantA->id, $this->other->id))->toBeFalse()
            ->and($checker->isProductLinked($product->id, $variantA->id, null))->toBeTrue()
            ->and($checker->isProductLinked($product->id, $variantB->id, null))->toBeFalse();

        PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'P']);

        expect($checker->isProductLinked($product->id, $variantB->id, $this->other->id))->toBeTrue();
    });

    it('checks package lines by their line_type', function (): void {
        $checker = new PosLinkChecker($this->links);
        PosLinks::createLine(['line_type' => 'package', 'line_reference_id' => 4, 'branch_id' => $this->branch->id, 'pos_item_id' => 'PK']);

        expect($checker->isLineMapped('package', 4, $this->branch->id))->toBeTrue()
            ->and($checker->isLineMapped('package', 4, $this->other->id))->toBeFalse()
            ->and($checker->isLineMapped('bundle', 4, $this->branch->id))->toBeFalse();
    });
});

describe('PosLinkReviewsTable widget', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    });

    it('is hidden when there is nothing to review', function (): void {
        expect(PosLinkReviewsTable::canView())->toBeFalse();

        PosLinkReview::query()->create([
            'reason' => 'orphan', 'pos_item_id' => 'X', 'old_table' => 'product_pos_mappings', 'old_row_id' => 1, 'resolved_at' => now(),
        ]);

        expect(PosLinkReviewsTable::canView())->toBeFalse();
    });

    it('lists unresolved reviews in Arabic with item, branch and POS number, and resolves with «تم»', function (): void {
        $extra = ExtraOptionItem::factory()->create(['name' => 'Cheese', 'name_ar' => 'جبن إضافي']);
        $review = PosLinkReview::query()->create([
            'reason' => 'conflicting_extra_mapping',
            'linkable_type' => 'extra_item',
            'linkable_id' => $extra->id,
            'branch_id' => $this->branch->id,
            'pos_item_id' => 'POS-777',
            'old_table' => 'product_pos_mappings',
            'old_row_id' => 5,
        ]);
        PosLinkReview::query()->create([
            'reason' => 'orphan', 'linkable_type' => 'product', 'linkable_id' => 999999, 'pos_item_id' => 'POS-GONE',
            'old_table' => 'product_pos_mappings', 'old_row_id' => 6,
        ]);

        expect(PosLinkReviewsTable::canView())->toBeTrue();

        livewire(PosLinkReviewsTable::class)
            ->assertOk()
            ->assertSee('روابط تحتاج مراجعة')
            ->assertSee('جبن إضافي')
            ->assertSee($this->branch->name)
            ->assertSee('POS-777')
            ->assertSee('ربط مكرر للإضافة نفسها في الفرع نفسه، واعتُمد ربط آخر')
            ->assertSee('العنصر المربوط لم يعد موجوداً')
            ->callTableAction('resolve', $review)
            ->assertHasNoTableActionErrors()
            ->assertDontSee('POS-777');

        expect($review->refresh()->resolved_at)->not->toBeNull();
    });
});

describe('Filament form extenders', function (): void {
    it('use the branch grid with the right link type', function (): void {
        $grids = fn (array $components): array => collect($components)
            ->flatMap(fn ($component) => $component instanceof App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid
                ? [$component]
                : collect($component->getDefaultChildComponents())->flatMap(fn ($child) => $child instanceof App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid ? [$child] : collect($child->getDefaultChildComponents())->filter(fn ($c) => $c instanceof App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid)->all())->all())
            ->all();

        $type = function ($grid): string {
            $property = new ReflectionProperty($grid, 'linkType');

            return $property->getValue($grid)->value;
        };

        $product = $grids(app(App\Plugins\PosIntegration\src\Filament\Extenders\PosProductFormExtender::class)->tabs());
        $variant = $grids(app(App\Plugins\PosIntegration\src\Filament\Extenders\PosProductVariantFormExtender::class)->components());
        $extra = $grids(app(App\Plugins\PosIntegration\src\Filament\Extenders\PosExtraOptionFormExtender::class)->itemComponents());
        $package = $grids(app(App\Plugins\PosIntegration\src\Filament\Contributors\PosPackageMappingFormContributor::class)->components());

        expect($product)->toHaveCount(1)->and($type($product[0]))->toBe('product')
            ->and($variant)->toHaveCount(1)->and($type($variant[0]))->toBe('variant')
            ->and($extra)->toHaveCount(1)->and($type($extra[0]))->toBe('extra_item')
            ->and($package)->toHaveCount(1)->and($type($package[0]))->toBe('package');
    });
});
