<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration;

use App\Core\Contracts\SettingsRepository;
use App\Plugins\PosIntegration\src\DTOs\PosIntegrationConfig;
use Illuminate\Support\ServiceProvider;

final class PosIntegrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                src\Console\Commands\AlertStuckPosOrdersCommand::class,
                src\Console\Commands\CreateTestOrder::class,
            ]);
        }

        // Composition Root: Bind typed Config DTO (Pattern 1)
        $this->app->singleton(PosIntegrationConfig::class, function ($app) {
            $settings = $app->make(SettingsRepository::class);

            $masterRepoUrl = (string) $settings->get(src\Settings\PosSettingKey::PRODUCTS_REPO_LINK, '');
            $masterApiKey = (string) $settings->get(src\Settings\PosSettingKey::PRODUCTS_REPO_API_KEY, '');

            // The products source branch wins; its saved link and POS key replace the legacy settings.
            $sourceBranchId = $settings->get(src\Settings\PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID);
            $sourceBranchId = is_numeric($sourceBranchId) ? (int) $sourceBranchId : null;
            $sourceBranch = $sourceBranchId !== null ? \App\Plugins\LocationsDelivery\src\Models\Branch::query()->find($sourceBranchId) : null;
            if ($sourceBranch !== null && mb_trim((string) $sourceBranch->link) !== '') {
                $masterRepoUrl = (string) $sourceBranch->link;
                $masterApiKey = (string) $sourceBranch->getAttribute('pos_api_key');
            } else {
                $sourceBranchId = null;
            }

            return new PosIntegrationConfig(
                masterRepoUrl: $masterRepoUrl,
                masterApiKey: $masterApiKey,
                autoAcceptOrders: (bool) $settings->get('pos-integration.auto_accept_orders', false),
                timeoutSeconds: (int) $settings->get('pos-integration.timeout_seconds', 30),
                enabled: (bool) $settings->get('pos-integration.enabled', true),
                sourceBranchId: $sourceBranchId
            );
        });

        $this->app->singleton(src\Settings\PosSettingsSection::class);
        $this->app->tag([src\Settings\PosSettingsSection::class], 'store-settings.sections');

        // Products with no POS link cannot be added to the cart (ADR 0003).
        $this->app->tag([src\Cart\PosLinkedProductAvailability::class], 'cart-engine.product-availability');

        // Plugin domain bindings
        $this->app->singleton(
            src\Services\POS\Contracts\POSApiClientInterface::class,
            src\Services\POS\POSApiClient::class
        );
        $this->app->bind(
            src\Services\POS\Contracts\PosMasterClient::class,
            src\Services\POS\HttpPosMasterClient::class
        );
        $this->app->singleton(
            src\Services\POS\Contracts\POSProductResolverInterface::class,
            src\Services\POS\POSProductResolver::class
        );
        $this->app->singleton(
            src\Services\POS\POSCustomerDataFormatter::class,
            src\Services\POS\POSCustomerDataFormatter::class
        );
        $this->app->singleton(
            src\Services\POS\Contracts\OrderPOSPayloadBuilderInterface::class,
            src\Services\POS\OrderPOSPayloadBuilder::class
        );
        $this->app->bind(
            src\Services\POS\Contracts\POSErrorResponseHandlerInterface::class,
            src\Services\POS\POSErrorResponseHandler::class
        );
        $this->app->bind(
            src\Services\OrderPOSService::class,
            src\Services\OrderPOSService::class
        );
        $this->app->singleton(
            src\Services\PosCatalogDiff::class,
            src\Services\PosCatalogDiff::class
        );
        $this->app->singleton(src\Services\PosCatalogOptions::class);
        $this->app->singleton(
            src\Services\PosProductImporter::class,
            src\Services\PosProductImporter::class
        );

        // Catalog form extenders
        $this->app->singleton(src\Filament\Extenders\PosProductFormExtender::class);
        $this->app->tag([src\Filament\Extenders\PosProductFormExtender::class], 'catalog.product.form');

        $this->app->singleton(src\Filament\Extenders\PosProductVariantFormExtender::class);
        $this->app->tag([src\Filament\Extenders\PosProductVariantFormExtender::class], 'catalog.product-variant.form');

        $this->app->singleton(src\Filament\Extenders\PosExtraOptionFormExtender::class);
        $this->app->tag([src\Filament\Extenders\PosExtraOptionFormExtender::class], 'catalog.extra-option.form');

        $this->app->singleton(src\Filament\Contributors\PosPackageMappingFormContributor::class);
        $this->app->tag([src\Filament\Contributors\PosPackageMappingFormContributor::class], 'admin.form.combo-packages.package');

        $this->app->singleton(src\Filament\Contributors\PosBranchApiKeyFormContributor::class);
        $this->app->tag([src\Filament\Contributors\PosBranchApiKeyFormContributor::class], 'admin.form.locations-delivery.branch');

        $this->app->singleton(src\Filament\Contributors\PosPackageHealthColumnContributor::class);
        $this->app->tag([src\Filament\Contributors\PosPackageHealthColumnContributor::class], 'admin.table.combo-packages.packages');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/lang', 'pos-integration');

        $this->loadViewsFrom(__DIR__.'/resources/views', 'pos-integration');

        $this->registerRelations();
        $this->registerOwnerCleanup();

        if (file_exists(__DIR__.'/routes/tenant.php')) {
            $this->loadRoutesFrom(__DIR__.'/routes/tenant.php');
        }
    }

    private function registerRelations(): void
    {
        \App\Plugins\OrderManagement\src\Models\Order::resolveRelationUsing('posDelivery', function ($order) {
            return $order->hasOne(src\Models\OrderPosDelivery::class, 'order_id');
        });

        \App\Plugins\OrderManagement\src\Models\Order::resolveRelationUsing('posDeliveryAttempts', function ($order) {
            return $order->hasManyThrough(src\Models\OrderPosDeliveryAttempt::class, src\Models\OrderPosDelivery::class, 'order_id', 'delivery_id');
        });

        // Links to a product / variant / add-on item are rows of pos_links with the matching
        // linkable_type. The forms save through PosLinkRepository (PosLinksGrid); these
        // relations are for reading and counting.
        \App\Plugins\CatalogProducts\src\Models\Product::resolveRelationUsing('posMappings', function ($product) {
            return $product->hasMany(src\Models\PosLink::class, 'linkable_id')
                ->where('linkable_type', src\Enums\PosLinkType::Product->value);
        });

        \App\Plugins\CatalogProducts\src\Models\ProductVariant::resolveRelationUsing('posMappings', function ($variant) {
            return $variant->hasMany(src\Models\PosLink::class, 'linkable_id')
                ->where('linkable_type', src\Enums\PosLinkType::Variant->value);
        });

        \App\Plugins\CatalogProducts\src\Models\ExtraOptionItem::resolveRelationUsing('posMappings', function ($extraOptionItem) {
            return $extraOptionItem->hasMany(src\Models\PosLink::class, 'linkable_id')
                ->where('linkable_type', src\Enums\PosLinkType::ExtraItem->value);
        });

        \App\Plugins\LocationsDelivery\src\Models\Branch::resolveRelationUsing('posMappings', function ($branch) {
            return $branch->hasMany(src\Models\PosLink::class);
        });
    }

    /**
     * A link has no foreign key to its owner (the owner is one of several tables), so it is
     * removed when the owner is deleted. Packages are soft-deleted by the combo-packages
     * plugin, which this plugin does not depend on: their links stay until the package is
     * linked again, and readers ignore links whose owner no longer exists.
     */
    private function registerOwnerCleanup(): void
    {
        $cleanup = [
            \App\Plugins\CatalogProducts\src\Models\Product::class => src\Enums\PosLinkType::Product,
            \App\Plugins\CatalogProducts\src\Models\ProductVariant::class => src\Enums\PosLinkType::Variant,
            \App\Plugins\CatalogProducts\src\Models\ExtraOptionItem::class => src\Enums\PosLinkType::ExtraItem,
        ];

        foreach ($cleanup as $model => $type) {
            $model::deleted(function ($owner) use ($type): void {
                app(src\Services\PosLinkRepository::class)->deleteForTarget($type, (int) $owner->getKey());
            });
        }
    }
}
