<?php

declare(strict_types=1);

use App\Plugins\CartEngine\src\Models\CartItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Models\OrderItem;

it('keeps the customer note on a regular product from the cart to the order item', function () {
    $product = Product::factory()->create(['base_price' => 60.00, 'is_active' => true]);
    $branch = Branch::factory()->create();

    $this->postJson(route('api.cart.store'), [
        'product_id' => $product->id,
        'quantity' => '1',
        'notes' => 'سكر خفيف بدون رغوة',
    ])->assertSuccessful();

    expect(CartItem::query()->where('product_id', $product->id)->value('notes'))->toBe('سكر خفيف بدون رغوة');

    $response = $this->postJson(route('api.orders.place'), [
        'branch_id' => $branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ])->assertSuccessful();

    $orderItem = OrderItem::query()->where('order_id', $response->json('data.order_id'))->firstOrFail();
    expect($orderItem->notes)->toBe('سكر خفيف بدون رغوة');
});

it('keeps the same product with different notes as separate cart lines', function () {
    $product = Product::factory()->create(['base_price' => 60.00, 'is_active' => true]);

    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1', 'notes' => 'بدون سكر'])->assertSuccessful();
    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1', 'notes' => 'سكر زيادة'])->assertSuccessful();
    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '2', 'notes' => 'بدون سكر'])->assertSuccessful();

    $lines = CartItem::query()->where('product_id', $product->id)->orderBy('id')->get(['notes', 'quantity']);

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->notes)->toBe('بدون سكر')
        ->and((float) $lines[0]->quantity)->toBe(3.0)
        ->and($lines[1]->notes)->toBe('سكر زيادة');
});

it('still merges repeated adds of a product without notes', function () {
    $product = Product::factory()->create(['base_price' => 60.00, 'is_active' => true]);

    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();
    $this->postJson(route('api.cart.store'), ['product_id' => $product->id, 'quantity' => '1'])->assertSuccessful();

    expect(CartItem::query()->where('product_id', $product->id)->count())->toBe(1);
});
