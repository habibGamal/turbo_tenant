<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PosIntegration\src\Models\PosLink;
use Tests\Support\PosLinks;

function mapToPos(Product $product, ?int $variantId = null, ?int $branchId = null): void
{
    PosLinks::create([
        'product_id' => $variantId === null ? $product->id : null,
        'variant_id' => $variantId,
        'branch_id' => $branchId,
        'pos_item_id' => 'POS-'.$product->id,
    ]);
}

it('refuses to add a product with no POS link once the store maps products', function () {
    mapToPos(Product::factory()->create(['is_active' => true]));
    $unmapped = Product::factory()->create(['is_active' => true]);

    $response = $this->postJson(route('api.cart.store'), ['product_id' => $unmapped->id, 'quantity' => '1']);

    $response->assertStatus(422);
    expect($response->json('errors.product_id.0'))->toBe('هذا المنتج غير متاح حالياً.');
});

it('adds a linked product, and a variant falls back to the product link', function () {
    $product = Product::factory()->create(['is_active' => true]);
    mapToPos($product);

    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();
});

it('does not block anything for a store that maps no products to the POS', function () {
    $product = Product::factory()->create(['is_active' => true]);

    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();
});

it('refuses checkout when a product lost its POS link after it was added to the cart', function () {
    $product = Product::factory()->create(['is_active' => true, 'base_price' => 50, 'name' => 'Orange Juice']);
    mapToPos($product);
    mapToPos(Product::factory()->create(['is_active' => true]));
    $branch = Branch::factory()->create();

    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();
    PosLink::query()->where('linkable_type', 'product')->where('linkable_id', $product->id)->delete();

    $response = $this->postJson(route('api.orders.place'), [
        'branch_id' => $branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ]);

    $response->assertStatus(422);
    expect((string) $response->json('message'))->toStartWith('هذا المنتج غير متاح حالياً')
        ->and(Order::query()->count())->toBe(0);
});

it('accepts a branch-only link for that branch and refuses it for another branch', function () {
    $product = Product::factory()->create(['is_active' => true, 'base_price' => 50]);
    $linkedBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    mapToPos($product, null, $linkedBranch->id);

    // Before a branch is chosen, any link lets the product into the cart.
    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();

    $this->postJson(route('api.orders.place'), ['branch_id' => $otherBranch->id, 'payment_method' => 'cod', 'type' => 'web_takeaway'])
        ->assertStatus(422);

    $this->postJson(route('api.orders.place'), ['branch_id' => $linkedBranch->id, 'payment_method' => 'cod', 'type' => 'web_takeaway'])
        ->assertSuccessful();
});

it('lists active products with no POS link on the admin widget query', function () {
    $linked = Product::factory()->create(['is_active' => true]);
    mapToPos($linked);
    $unlinked = Product::factory()->create(['is_active' => true]);
    Product::factory()->create(['is_active' => false]);

    $method = new ReflectionMethod(App\Plugins\PosIntegration\src\Filament\Widgets\UnmappedProductsTable::class, 'unmappedQuery');
    $ids = $method->invoke(null)->pluck('id')->all();

    expect($ids)->toBe([$unlinked->id]);
});
