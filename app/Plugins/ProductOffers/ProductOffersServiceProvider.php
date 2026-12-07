<?php

declare(strict_types=1);

namespace App\Plugins\ProductOffers;

use App\Plugins\CatalogProducts\src\Models\Product;
use Illuminate\Support\ServiceProvider;

final class ProductOffersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(src\Services\ProductOfferResolver::class);

        $this->app->singleton(src\Cart\ProductOfferPriceAdjuster::class);
        $this->app->tag([src\Cart\ProductOfferPriceAdjuster::class], 'cart-engine.price-adjusters');

        $this->app->singleton(src\Catalog\ProductOffersContributor::class);
        $this->app->tag([src\Catalog\ProductOffersContributor::class], 'catalog.product.details');

        $this->app->singleton(src\Catalog\OfferedProductsSource::class);
        $this->app->tag([src\Catalog\OfferedProductsSource::class], 'catalog.section-sources');

        $this->app->singleton(src\Filament\Extenders\ProductOffersFormExtender::class);
        $this->app->tag([src\Filament\Extenders\ProductOffersFormExtender::class], 'catalog.product.form');
    }

    public function boot(): void
    {
        Product::resolveRelationUsing('offerRules', function (Product $product) {
            return $product->hasMany(src\Models\ProductOfferRule::class, 'product_id');
        });
    }
}
