<?php

declare(strict_types=1);

use App\Models\User;
use App\Plugins\CatalogProducts\src\Enums\SectionType;
use App\Plugins\CatalogProducts\src\Filament\Resources\Sections\Pages\CreateSection;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\Section;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderItem;
use App\Plugins\ProductOffers\src\Enums\OfferDiscountType;
use App\Plugins\ProductOffers\src\Models\ProductOfferRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function sectionOf(SectionType $type, string $title = 'S'): Section
{
    return Section::create(['title' => $title, 'location' => 'home', 'type' => $type, 'is_active' => true, 'sort_order' => 1]);
}

function sellUnits(Product $product, float $quantity, array $order = []): void
{
    $order = Order::factory()->create(array_merge([
        'status' => 'completed',
        'payment_method' => 'cod',
        'payment_status' => 'pending',
        'coupon_id' => null,
    ], $order));

    OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => $quantity]);
}

function sectionsData(): array
{
    return test()->getJson(route('api.catalog-products.sections'))->assertSuccessful()->json('data');
}

it('defaults existing and new sections to manual', function () {
    $section = Section::create(['title' => 'Old', 'location' => 'home', 'is_active' => true]);

    expect($section->fresh()->type)->toBe(SectionType::Manual);
});

it('hides a best sellers section while the store has no sales', function () {
    Product::factory()->count(3)->create(['is_active' => true]);
    sectionOf(SectionType::BestSellers);

    expect(sectionsData())->toBe([]);
});

it('ranks best sellers by units sold and ignores cancelled, returned and unpaid online orders', function () {
    [$a, $b, $c, $inactive] = Product::factory()->count(4)->create(['is_active' => true]);
    $inactive->update(['is_active' => false]);

    sellUnits($a, 2);
    sellUnits($b, 5);
    sellUnits($a, 1);
    sellUnits($c, 50, ['status' => 'cancelled']);
    sellUnits($c, 50, ['status' => 'returned']);
    sellUnits($c, 50, ['payment_method' => 'card', 'payment_status' => 'failed']);
    sellUnits($c, 50, ['payment_method' => 'card', 'payment_status' => 'pending']);
    sellUnits($inactive, 100);

    $section = sectionOf(SectionType::BestSellers);
    $data = sectionsData();

    expect($data)->toHaveCount(1)
        ->and($data[0]['id'])->toBe($section->id)
        ->and($data[0]['type'])->toBe('best_sellers')
        ->and(array_column($data[0]['products'], 'id'))->toBe([$b->id, $a->id]);
});

it('counts paid online orders and falls back to older sales when none are recent', function () {
    [$a, $b] = Product::factory()->count(2)->create(['is_active' => true]);

    sellUnits($a, 1, ['payment_method' => 'card', 'payment_status' => 'completed', 'created_at' => now()->subDays(200)]);
    sellUnits($b, 3, ['created_at' => now()->subDays(120)]);
    sectionOf(SectionType::BestSellers);

    expect(array_column(sectionsData()[0]['products'], 'id'))->toBe([$b->id, $a->id]);
});

it('prefers recent sales over older ones', function () {
    [$old, $recent] = Product::factory()->count(2)->create(['is_active' => true]);

    sellUnits($old, 40, ['created_at' => now()->subDays(150)]);
    sellUnits($recent, 1, ['created_at' => now()->subDays(3)]);
    sectionOf(SectionType::BestSellers);

    expect(array_column(sectionsData()[0]['products'], 'id'))->toBe([$recent->id]);
});

it('hides a discounts section when nothing is discounted', function () {
    Product::factory()->create(['is_active' => true, 'base_price' => 100, 'price_after_discount' => null]);
    Product::factory()->create(['is_active' => true, 'base_price' => 100, 'price_after_discount' => 100]);
    $product = Product::factory()->create(['is_active' => true, 'base_price' => 100, 'price_after_discount' => null]);
    ProductOfferRule::create(['product_id' => $product->id, 'discount_type' => OfferDiscountType::Percent, 'discount_value' => 20, 'ends_at' => now()->subDay()]);
    ProductOfferRule::create(['product_id' => $product->id, 'discount_type' => OfferDiscountType::Percent, 'discount_value' => 20, 'is_active' => false]);
    sectionOf(SectionType::Discounted);

    expect(sectionsData())->toBe([]);
});

it('lists discounted prices and valid offers together, biggest discount first, with the offer label as badge', function () {
    $tenOff = Product::factory()->create(['is_active' => true, 'base_price' => 100, 'price_after_discount' => 90]);
    $offer = Product::factory()->create(['is_active' => true, 'base_price' => 100, 'price_after_discount' => null]);
    $fixed = Product::factory()->create(['is_active' => true, 'base_price' => 200, 'price_after_discount' => null]);
    ProductOfferRule::create(['product_id' => $offer->id, 'discount_type' => OfferDiscountType::Percent, 'discount_value' => 30, 'ends_at' => now()->addDay()]);
    ProductOfferRule::create(['product_id' => $offer->id, 'discount_type' => OfferDiscountType::Percent, 'discount_value' => 5]);
    ProductOfferRule::create(['product_id' => $fixed->id, 'discount_type' => OfferDiscountType::Fixed, 'discount_value' => 40, 'min_quantity' => 2]);
    sectionOf(SectionType::Discounted);

    $products = sectionsData()[0]['products'];

    expect(array_column($products, 'id'))->toBe([$offer->id, $fixed->id, $tenOff->id])
        ->and($products[0]['badge'])->toBe('خصم 30%')
        ->and($products[1]['badge'])->toBe('خصم 40 على كل وحدة عند طلب 2 أو أكثر')
        ->and($products[2]['badge'])->toBeNull();
});

it('shows the newest active products first', function () {
    $older = Product::factory()->create(['is_active' => true, 'created_at' => now()->subDays(2)]);
    $newer = Product::factory()->create(['is_active' => true, 'created_at' => now()->subDay()]);
    Product::factory()->create(['is_active' => false, 'created_at' => now()]);
    sectionOf(SectionType::Newest);

    expect(array_column(sectionsData()[0]['products'], 'id'))->toBe([$newer->id, $older->id]);
});

it('caps automatic sections at the per-section limit', function () {
    Product::factory()->count(15)->create(['is_active' => true]);
    sectionOf(SectionType::Newest);

    expect(sectionsData()[0]['products'])->toHaveCount(12);
});

it('hides a manual section whose products are all inactive', function () {
    $section = sectionOf(SectionType::Manual);
    $section->products()->attach(Product::factory()->create(['is_active' => false])->id);
    $kept = sectionOf(SectionType::Manual, 'Kept');
    $kept->products()->attach(Product::factory()->create(['is_active' => true])->id);

    expect(array_column(sectionsData(), 'title'))->toBe(['Kept']);
});

it('lets an admin create an automatic section without choosing products', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Livewire\Livewire::test(CreateSection::class)
        ->fillForm([
            'title' => 'Best sellers',
            'title_ar' => 'الأكثر مبيعًا',
            'location' => 'home',
            'type' => SectionType::BestSellers->value,
            'sort_order' => 1,
            'is_active' => true,
        ])
        ->assertFormFieldIsHidden('products')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Section::query()->where('title', 'Best sellers')->value('type'))->toBe(SectionType::BestSellers);
});

it('serves a best sellers section on a cache store without tags', function () {
    config(['cache.default' => 'file']);
    $product = Product::factory()->create(['is_active' => true]);
    sellUnits($product, 2);
    sectionOf(SectionType::BestSellers);

    expect(array_column(sectionsData()[0]['products'], 'id'))->toBe([$product->id]);
});
