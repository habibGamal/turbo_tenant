<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\OrderManagement\src\Support\OrderManagementSettings;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;
use App\Plugins\StoreSettings\src\Services\SettingService;

beforeEach(function (): void {
    app(SettingService::class)->set(OrderManagementSettings::INTEGRATION_TOKEN_KEY, 'pos-token');
});

function pushCatalog(array $items): Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer pos-token')->postJson('/api/pos-catalog', ['items' => $items]);
}

it('updates the base price and on/off of every website product linked to the POS item', function (): void {
    $a = Product::factory()->create(['base_price' => 100, 'price_after_discount' => 100, 'is_active' => true]);
    $b = Product::factory()->create(['base_price' => 100, 'price_after_discount' => 100, 'is_active' => true]);
    $other = Product::factory()->create(['base_price' => 100, 'price_after_discount' => 100, 'is_active' => true]);
    $branch = Branch::factory()->create();
    ProductPosMapping::factory()->create(['product_id' => $a->id, 'branch_id' => null, 'pos_item_id' => 'ESP']);
    ProductPosMapping::factory()->create(['product_id' => $b->id, 'branch_id' => $branch->id, 'pos_item_id' => 'ESP']);
    ProductPosMapping::factory()->create(['product_id' => $other->id, 'branch_id' => null, 'pos_item_id' => 'LAT']);

    pushCatalog([['productRef' => 'ESP', 'price' => 120, 'isActive' => false], ['productRef' => 'NOPE', 'price' => 5]])
        ->assertOk()
        ->assertJsonPath('updated', 2)
        ->assertJsonPath('unlinked', ['NOPE']);

    foreach ([$a, $b] as $product) {
        $product->refresh();
        expect((float) $product->base_price)->toBe(120.0)
            ->and((float) $product->price_after_discount)->toBe(120.0)
            ->and($product->is_active)->toBeFalse();
    }
    expect((float) $other->refresh()->base_price)->toBe(100.0);
});

it('keeps a discount set on the website when the base price changes', function (): void {
    $product = Product::factory()->create(['base_price' => 100, 'price_after_discount' => 80, 'is_active' => true]);
    ProductPosMapping::factory()->create(['product_id' => $product->id, 'branch_id' => null, 'pos_item_id' => 'ESP']);

    pushCatalog([['productRef' => 'ESP', 'price' => 110]])->assertOk()->assertJsonPath('updated', 1);

    $product->refresh();
    expect((float) $product->base_price)->toBe(110.0)
        ->and((float) $product->price_after_discount)->toBe(80.0);
});

it('needs the integration token', function (): void {
    $this->postJson('/api/pos-catalog', ['items' => [['productRef' => 'ESP', 'price' => 1]]])->assertUnauthorized();
});
