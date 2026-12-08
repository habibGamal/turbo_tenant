<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\DTOs;

/**
 * masterRepoUrl / masterApiKey are the link and POS key of the products source branch, or the
 * legacy repository settings when no source branch is chosen.
 */
final readonly class PosIntegrationConfig
{
    public function __construct(
        public string $masterRepoUrl = '',
        public string $masterApiKey = '',
        public bool $autoAcceptOrders = false,
        public int $timeoutSeconds = 30,
        public bool $enabled = true,
        public ?int $sourceBranchId = null
    ) {}
}
