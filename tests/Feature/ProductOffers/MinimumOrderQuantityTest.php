<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->product = Product::factory()->create([
        'base_price' => 10.00,
        'is_active' => true,
        'min_order_quantity' => 3,
    ]);
});

it('rejects adding fewer than the minimum quantity', function () {
    $this->postJson(route('api.cart.store'), ['product_id' => $this->product->id, 'quantity' => '2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['quantity']);

    $this->postJson(route('api.cart.store'), ['product_id' => $this->product->id, 'quantity' => '3'])
        ->assertSuccessful();
});

it('rejects lowering a cart line below the minimum quantity', function () {
    $item = $this->postJson(route('api.cart.store'), ['product_id' => $this->product->id, 'quantity' => '4'])
        ->assertSuccessful()->json('data.items.0.id');

    $this->patchJson(route('api.cart.update', $item), ['quantity' => '2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['quantity']);

    $this->patchJson(route('api.cart.update', $item), ['quantity' => '3'])->assertSuccessful();
});

it('rejects an order whose cart line is below a minimum raised after it was added', function () {
    $this->product->update(['min_order_quantity' => 1]);
    $this->postJson(route('api.cart.store'), ['product_id' => $this->product->id, 'quantity' => '1'])->assertSuccessful();
    $this->product->update(['min_order_quantity' => 5]);

    $this->postJson(route('api.orders.place'), [
        'branch_id' => Branch::factory()->create(['is_active' => true])->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ])->assertStatus(422);
});

it('does not apply the minimum to products sold by weight', function () {
    $weight = App\Plugins\CatalogProducts\src\Models\WeightOption::factory()->create(['unit' => 'kg']);
    $value = $weight->values()->create(['value' => '0.250', 'label' => '250g', 'sort_order' => 1]);
    $this->product->update(['sell_by_weight' => true, 'weight_options_id' => $weight->id]);

    expect($this->product->fresh()->minimumOrderQuantity())->toBe(1);

    $this->postJson(route('api.cart.store'), [
        'product_id' => $this->product->id,
        'quantity' => '0.25',
        'weight_option_value_id' => $value->id,
    ])->assertSuccessful();
});

it('exposes the minimum on the product list', function () {
    $this->getJson(route('api.catalog-products.index'))->assertSuccessful()
        ->assertJsonFragment(['min_order_quantity' => 3]);
});
