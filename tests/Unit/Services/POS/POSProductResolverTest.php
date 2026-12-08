<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\ProductVariant;
use App\Plugins\CatalogProducts\src\Models\WeightOptionValue;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderItem;
use App\Plugins\OrderManagement\src\Models\OrderItemExtra;
use App\Plugins\PosIntegration\src\Services\POS\POSProductResolver;
use Tests\Support\PosLinks;

beforeEach(function () {
    $this->resolver = app(POSProductResolver::class);
});

describe('POSProductResolver', function () {
    it('returns null when main product has no POS mapping', function () {
        $product = Product::factory()->create();
        $order = Order::factory()->create();
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $order->branch_id);

        expect($result)->toBeNull();
    });

    it('resolves simple 1-to-1 product mapping with posRefObj conforming to API doc', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        PosLinks::create([
            'product_id' => $product->id,
            'pos_item_id' => 'BURGER-SINGLE',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'notes' => 'No onions',
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result)->not->toBeNull()
            ->and($result['quantity'])->toBe(2.0)
            ->and($result['notes'])->toBe('No onions')
            ->and($result['posRefObj'])->toBe([
                [
                    'productRef' => 'BURGER-SINGLE',
                    'quantity' => 1,
                ],
            ]);
    });

    it('resolves variant-specific mapping when available', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => null,
            'pos_item_id' => 'BASE-PRODUCT',
            'branch_id' => $branch->id,
        ]);

        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'pos_item_id' => 'VARIANT-PRODUCT',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result['posRefObj'])->toBe([
            [
                'productRef' => 'VARIANT-PRODUCT',
                'quantity' => 1,
            ],
        ]);
    });

    it('keeps the variant name in the notes when the variant has its own mapping', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Light',
        ]);

        // Common setup: the variant is mapped to the same POS product as the base item.
        foreach ([null, $variant->id] as $variantId) {
            PosLinks::create([
                'product_id' => $product->id,
                'variant_id' => $variantId,
                'pos_item_id' => 'KOFE-SPICED',
                'branch_id' => $branch->id,
            ]);
        }

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'variant_name_ar' => null,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result['posRefObj'][0]['productRef'])->toBe('KOFE-SPICED')
            ->and($result['notes'])->toBe('json::'.json_encode(['النوع' => 'Light'], JSON_UNESCAPED_UNICODE));
    });

    it('falls back to base product mapping and adds variant name to notes when variant has no mapping', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Large Size',
        ]);

        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => null,
            'pos_item_id' => 'BASE-PRODUCT',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result['posRefObj'][0]['productRef'])->toBe('BASE-PRODUCT')
            ->and($result['notes'])->toBe('json::'.json_encode(['النوع' => 'Large Size'], JSON_UNESCAPED_UNICODE));
    });

    it('sends mapped extras as their own lines, not inside the product posRefObj', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $extraItem = ExtraOptionItem::factory()->create(['name' => 'Extra Cheese']);

        PosLinks::create([
            'product_id' => $product->id,
            'pos_item_id' => 'MAIN-BURGER',
            'branch_id' => $branch->id,
        ]);

        PosLinks::create([
            'extra_option_item_id' => $extraItem->id,
            'pos_item_id' => 'EXTRA-CHEESE',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name_ar' => 'برجر',
            'quantity' => 1,
        ]);

        OrderItemExtra::factory()->create([
            'order_item_id' => $item->id,
            'extra_option_item_id' => $extraItem->id,
            'quantity' => 3,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result['posRefObj'])->toBe([[
            'productRef' => 'MAIN-BURGER',
            'quantity' => 1,
        ]])
            ->and($result['notes'])->toBe('')
            ->and($this->resolver->resolveExtraLines($item, $branch->id))->toBe([[
                'quantity' => 3,
                'notes' => 'إضافة على: برجر',
                'posRefObj' => [['productRef' => 'EXTRA-CHEESE', 'quantity' => 1]],
            ]]);
    });

    it('handles weighted item multiplier correctly for extra quantities and notes', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $extraItem = ExtraOptionItem::factory()->create(['name' => 'Sauce']);
        $weightOption = WeightOptionValue::factory()->create([
            'value' => '0.500',
            'label' => '500g',
        ]);

        PosLinks::create([
            'product_id' => $product->id,
            'pos_item_id' => 'STEAK-MEAT',
            'branch_id' => $branch->id,
        ]);

        PosLinks::create([
            'extra_option_item_id' => $extraItem->id,
            'pos_item_id' => 'EXTRA-SAUCE',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'weight_option_value_id' => $weightOption->id,
            'weight_multiplier' => 2,
            'quantity' => 1,
        ]);

        OrderItemExtra::factory()->create([
            'order_item_id' => $item->id,
            'extra_option_item_id' => $extraItem->id,
            'extra_name' => 'Sauce',
            'quantity' => 2,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        // Add-on count = add-on qty x weight multiplier (2 x 2), never x the weight in kg.
        expect($result['posRefObj'])->toHaveCount(1)
            ->and($this->resolver->resolveExtraLines($item, $branch->id)[0]['quantity'])->toBe(4)
            ->and($result['notes'])->toBe('json::'.json_encode(['الوزن' => '(2 x) 500g'], JSON_UNESCAPED_UNICODE));
    });

    it('resolves variant mapping even when base product has no mapping', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        // Only create mapping for variant, no base product mapping
        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'pos_item_id' => 'VARIANT-ONLY-REF',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result)->not->toBeNull()
            ->and($result['posRefObj'][0]['productRef'])->toBe('VARIANT-ONLY-REF');
    });

    it('prioritizes branch-specific mapping over global fallback mapping', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();

        // Global fallback mapping (branch_id = null)
        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => null,
            'pos_item_id' => 'GLOBAL-REF',
            'branch_id' => null,
        ]);

        // Branch-specific mapping
        PosLinks::create([
            'product_id' => $product->id,
            'variant_id' => null,
            'pos_item_id' => 'BRANCH-REF',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result)->not->toBeNull()
            ->and($result['posRefObj'][0]['productRef'])->toBe('BRANCH-REF');
    });

    it('ignores extras without extra_option_item_id when building posRefObj', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();

        PosLinks::create([
            'product_id' => $product->id,
            'pos_item_id' => 'MAIN-BURGER',
            'branch_id' => $branch->id,
        ]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => null,
            'quantity' => 1,
        ]);

        OrderItemExtra::factory()->create([
            'order_item_id' => $item->id,
            'extra_option_item_id' => null,
            'extra_name' => 'Custom Spice',
            'extra_name_ar' => 'بهارات خاصة',
            'quantity' => 1,
        ]);

        $result = $this->resolver->resolveOrderItem($item, $branch->id);

        expect($result['posRefObj'])->toHaveCount(1)
            ->and($result['posRefObj'][0]['productRef'])->toBe('MAIN-BURGER')
            ->and($result['notes'])->toBe('json::'.json_encode(['اضافات' => 'بهارات خاصة (x1)'], JSON_UNESCAPED_UNICODE));
    });

    it('returns a clone carrying the order links without mutating the original instance', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => null,
            'quantity' => 1,
        ]);

        $original = $this->resolver;
        $loaded = $original->withLinksForOrder($order->fresh());

        expect($loaded)->not->toBe($original)
            ->and($loaded)->toBeInstanceOf(POSProductResolver::class);

        // The link is created after the preload: only the preloaded clone does not see it.
        PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'LATE-REF', 'branch_id' => $branch->id]);

        expect($loaded->resolveOrderItem($item, $branch->id))->toBeNull()
            ->and($original->resolveOrderItem($item, $branch->id)['posRefObj'][0]['productRef'])->toBe('LATE-REF');
    });

    it('sends an add-on mapped once with the same ref on any product', function () {
        $branch = Branch::factory()->create();
        $extra = ExtraOptionItem::factory()->create(['pos_mapping_type' => 'pos_item']);
        PosLinks::create(['extra_option_item_id' => $extra->id, 'pos_item_id' => 'EXTRA-REF', 'branch_id' => $branch->id]);

        $refs = [];
        foreach ([Product::factory()->create(), Product::factory()->create()] as $product) {
            PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'PROD-'.$product->id, 'branch_id' => $branch->id]);
            $order = Order::factory()->create(['branch_id' => $branch->id]);
            $item = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1]);
            $itemExtra = OrderItemExtra::factory()->create([
                'order_item_id' => $item->id,
                'extra_option_item_id' => $extra->id,
                'quantity' => 1,
            ]);
            $item->setRelation('extras', collect([$itemExtra]));

            $refs[] = $this->resolver->resolveExtraLines($item, $branch->id)[0]['posRefObj'][0]['productRef'];
        }

        expect($refs)->toBe(['EXTRA-REF', 'EXTRA-REF']);
    });

    it('uses the variant link, then the product link, and the product link only when the variant has none', function () {
        $branch = Branch::factory()->create();
        $product = Product::factory()->create();
        $withLink = ProductVariant::factory()->create(['product_id' => $product->id]);
        $without = ProductVariant::factory()->create(['product_id' => $product->id]);
        PosLinks::create(['product_id' => $product->id, 'pos_item_id' => 'PRODUCT-GENERAL']);
        PosLinks::create(['variant_id' => $withLink->id, 'pos_item_id' => 'VARIANT-GENERAL']);
        PosLinks::create(['variant_id' => $withLink->id, 'pos_item_id' => 'VARIANT-BRANCH', 'branch_id' => $branch->id]);

        $order = Order::factory()->create(['branch_id' => $branch->id]);
        $resolve = fn (ProductVariant $variant, ?int $branchId) => $this->resolver->resolveOrderItem(
            OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1]),
            $branchId
        )['posRefObj'][0]['productRef'];

        expect($resolve($withLink, $branch->id))->toBe('VARIANT-BRANCH')
            ->and($resolve($withLink, null))->toBe('VARIANT-GENERAL')
            ->and($resolve($without, $branch->id))->toBe('PRODUCT-GENERAL');
    });
});
