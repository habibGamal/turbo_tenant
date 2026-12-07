<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\PosIntegration\src\Services\POS\OrderPOSPayloadBuilder;
use App\Plugins\ProductOffers\src\Enums\OfferDiscountType;
use App\Plugins\ProductOffers\src\Models\ProductOfferRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function offerFor(Product $product, array $attributes = []): ProductOfferRule
{
    return ProductOfferRule::create(array_merge([
        'product_id' => $product->id,
        'discount_type' => OfferDiscountType::Percent,
        'discount_value' => 10,
        'min_quantity' => 1,
        'is_active' => true,
    ], $attributes));
}

function addToCart(Product $product, string $quantity = '1'): Illuminate\Testing\TestResponse
{
    return test()->postJson(route('api.cart.store'), [
        'product_id' => $product->id,
        'quantity' => $quantity,
    ]);
}

beforeEach(function () {
    $this->product = Product::factory()->create(['base_price' => 100.00, 'price_after_discount' => null, 'is_active' => true]);
});

it('applies a percentage offer that is valid until a date', function () {
    offerFor($this->product, ['discount_value' => 20, 'ends_at' => now()->addDay()]);

    $response = addToCart($this->product, '2')->assertSuccessful();

    expect($response->json('data.items.0.subtotal'))->toBe(160)
        ->and($response->json('data.items.0.offer_discount'))->toBe(40)
        ->and($response->json('data.items.0.list_subtotal'))->toBe(200)
        ->and($response->json('data.total'))->toBe(160);
});

it('stops applying an offer once it has ended or before it starts', function () {
    offerFor($this->product, ['ends_at' => now()->subMinute()]);
    offerFor($this->product, ['starts_at' => now()->addHour()]);
    offerFor($this->product, ['is_active' => false, 'discount_value' => 50]);

    $response = addToCart($this->product)->assertSuccessful();

    expect($response->json('data.items.0.subtotal'))->toBe(100)
        ->and($response->json('data.items.0.offer_discount'))->toBe(0);
});

it('gives a bigger discount only once the quantity tier is reached', function () {
    offerFor($this->product, ['discount_value' => 10]);
    offerFor($this->product, ['discount_value' => 25, 'min_quantity' => 2]);

    $one = addToCart($this->product, '1')->assertSuccessful();
    expect($one->json('data.items.0.subtotal'))->toBe(90);

    $item = $one->json('data.items.0.id');
    $two = $this->patchJson(route('api.cart.update', $item), ['quantity' => '2'])->assertSuccessful();

    // The 25% tier replaces the 10% offer; they do not stack.
    expect($two->json('data.items.0.subtotal'))->toBe(150)
        ->and($two->json('data.items.0.offer_discount'))->toBe(50);
});

it('caps a fixed discount at the unit price', function () {
    offerFor($this->product, ['discount_type' => OfferDiscountType::Fixed, 'discount_value' => 500]);

    $response = addToCart($this->product)->assertSuccessful();

    expect($response->json('data.items.0.subtotal'))->toBe(0);
});

it('exposes the offers valid now and the minimum order quantity on the product resource', function () {
    $this->product->update(['min_order_quantity' => 3]);
    offerFor($this->product, ['discount_value' => 15, 'ends_at' => now()->addDay()]);
    offerFor($this->product, ['ends_at' => now()->subDay()]);

    $data = (new App\Plugins\CatalogProducts\src\Http\Resources\ProductResource($this->product->fresh(), app(App\Core\Plugins\Services\PluginContributions::class)))
        ->resolve(request());

    expect($data['min_order_quantity'])->toBe(3)
        ->and($data['offers'])->toHaveCount(1)
        ->and($data['offers'][0]['discount_value'])->toBe(15.0);
});

it('builds a readable label when the admin gives none', function () {
    $rule = offerFor($this->product, ['discount_value' => 25, 'min_quantity' => 2]);

    expect($rule->displayLabel())->toBe('خصم 25% عند طلب 2 أو أكثر')
        ->and(offerFor($this->product, ['label' => 'عرض الصيف'])->displayLabel())->toBe('عرض الصيف');
});

it('records the offer on the order and tells the POS the full discount', function () {
    offerFor($this->product, ['discount_value' => 20]);
    $branch = Branch::factory()->create(['is_active' => true]);
    addToCart($this->product, '2')->assertSuccessful();

    $this->postJson(route('api.orders.place'), [
        'branch_id' => $branch->id,
        'payment_method' => 'cod',
        'type' => 'web_takeaway',
    ])->assertSuccessful();

    $order = Order::query()->with('items')->latest('id')->firstOrFail();
    $item = $order->items->first();

    expect((float) $item->total)->toBe(160.0)
        ->and((float) $item->offer_discount)->toBe(40.0)
        ->and($item->offer_label)->toBe('خصم 20%')
        ->and((float) $order->sub_total)->toBe(160.0);

    $payload = app(OrderPOSPayloadBuilder::class)->build($order);

    expect($payload['order']['discount'])->toBe(40.0)
        ->and($payload['order']['total'])->toBe((float) $order->total);
});

it('lets an admin manage offers and the minimum quantity from the product form', function () {
    Illuminate\Support\Facades\Storage::fake('public');
    $this->actingAs(App\Models\User::factory()->create(['is_admin' => true]));

    Livewire\Livewire::test(App\Plugins\CatalogProducts\src\Filament\Resources\Products\Pages\EditProduct::class, ['record' => $this->product->getRouteKey()])
        ->fillForm([
            'image' => Illuminate\Http\UploadedFile::fake()->image('p.png', 800, 800),
            'min_order_quantity' => 2,
            'offerRules' => [
                ['discount_type' => 'percent', 'discount_value' => 15, 'min_quantity' => 2, 'is_active' => true],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->product->fresh()->min_order_quantity)->toBe(2)
        ->and($this->product->offerRules)->toHaveCount(1)
        ->and($this->product->offerRules->first()->min_quantity)->toBe(2);
});
