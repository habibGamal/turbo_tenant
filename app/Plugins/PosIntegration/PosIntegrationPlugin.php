<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration;

use App\Core\Plugins\AbstractTenantPlugin;
use App\Models\Tenant;
use App\Plugins\OrderManagement\src\Contracts\OrderPipelineRegistrar;
use App\Plugins\PosIntegration\src\Pipelines\ValidatePosLinkedLinesPipe;

final class PosIntegrationPlugin extends AbstractTenantPlugin
{
    public function bootForTenant(Tenant $tenant): void
    {
        // After the product checks (200) and package checks (210).
        app(OrderPipelineRegistrar::class)->registerValidationPipe(ValidatePosLinkedLinesPipe::class, 220);
    }
}
