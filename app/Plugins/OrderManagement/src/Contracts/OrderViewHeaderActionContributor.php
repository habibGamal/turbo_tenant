<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Contracts;

use App\Core\Plugins\Contracts\PluginContribution;
use Filament\Actions\Action;

/**
 * Adds Filament header actions to the OrderManagement ViewOrder page without
 * OrderManagement depending on the contributing plugin.
 * Tag: 'admin.page.order-management.view-order.actions'
 */
interface OrderViewHeaderActionContributor extends PluginContribution
{
    /**
     * @return array<Action>
     */
    public function actions(): array;
}
