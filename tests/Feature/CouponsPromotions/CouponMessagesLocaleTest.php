<?php

declare(strict_types=1);

use App\Plugins\CatalogProducts\src\Models\Category;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CouponsPromotions\src\Models\Coupon;

function addCouponTestItem(object $test, float $price = 100.0): void
{
    $product = Product::factory()->create([
        'category_id' => Category::factory()->create()->id,
        'base_price' => $price,
        'is_active' => true,
    ]);

    $test->postJson(route('api.cart.store'), [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertSuccessful();
}

it('answers coupon errors in Arabic when the storefront sends Accept-Language ar', function (array $attributes, string $message) {
    addCouponTestItem($this);
    Coupon::factory()->create(['code' => 'E2E-MSG', 'is_active' => true, 'expiry_date' => now()->addMonth(), ...$attributes]);

    $response = $this->withHeader('Accept-Language', 'ar')
        ->postJson(route('api.coupons.validate'), ['code' => 'E2E-MSG']);

    $response->assertStatus(422);
    expect($response->json('message'))->toBe($message);
})->with([
    'expired' => [['expiry_date' => now()->subDay()], 'انتهت صلاحية هذا الكوبون.'],
    'used up' => [['max_usage' => 1, 'usage_count' => 1], 'تم الوصول إلى الحد الأقصى لاستخدام هذا الكوبون.'],
    'below minimum' => [['conditions' => ['min_order_total' => 500]], 'الحد الأدنى لإجمالي الطلب لاستخدام هذا الكوبون هو 500 ج.م.'],
    'inactive (treated as unknown code)' => [['is_active' => false], 'رمز الكوبون غير صالح.'],
]);

it('answers an unknown code in Arabic', function () {
    $response = $this->withHeader('Accept-Language', 'ar-EG,ar;q=0.9,en;q=0.8')
        ->postJson(route('api.coupons.validate'), ['code' => 'NOPE-XYZ']);

    $response->assertStatus(422);
    expect($response->json('message'))->toBe('رمز الكوبون غير صالح.');
});

it('keeps English messages when the storefront asks for English', function () {
    addCouponTestItem($this);
    Coupon::factory()->create(['code' => 'E2E-OLD-EN', 'is_active' => true, 'expiry_date' => now()->subDay()]);

    $response = $this->withHeader('Accept-Language', 'en')
        ->postJson(route('api.coupons.validate'), ['code' => 'E2E-OLD-EN']);

    expect($response->json('message'))->toBe('This coupon has expired');
});
