<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Pipelines;

use App\Plugins\OrderManagement\src\Exceptions\OrderValidationException;
use App\Plugins\OrderManagement\src\Pipelines\Context\OrderValidationContext;
use App\Plugins\OrderManagement\src\Pipelines\Contracts\OrderValidationPipeInterface;
use App\Plugins\PosIntegration\src\Services\PosLinkChecker;
use Closure;

/**
 * Re-checks every line at checkout (mappings can change after an item was added
 * to the cart), so an order never carries a product the POS cannot see.
 * Unmapped extras are allowed: they reach the POS as notes on their line.
 */
final readonly class ValidatePosLinkedLinesPipe implements OrderValidationPipeInterface
{
    public function __construct(private PosLinkChecker $checker) {}

    public function handle(OrderValidationContext $context, Closure $next): mixed
    {
        if (! $this->checker->isEnforced()) {
            return $next($context);
        }

        $branchId = $context->data->branchId;

        foreach ($context->lines as $line) {
            if ($line->type === 'product' && $line->productId !== null) {
                if (! $this->checker->isProductLinked($line->productId, $line->variantId, $branchId)) {
                    throw OrderValidationException::withMessage($this->message($line->productNameAr ?: $line->productName));
                }

                continue;
            }

            if ($line->referenceId !== null && $this->checker->isLineMapped($line->type, $line->referenceId, $branchId)) {
                continue;
            }

            foreach ($line->components as $component) {
                if (! $this->checker->isProductLinked($component->productId, $component->variantId, $branchId)) {
                    throw OrderValidationException::withMessage($this->message($component->productNameAr ?: $component->productName));
                }
            }
        }

        return $next($context);
    }

    private function message(string $productName): string
    {
        return mb_rtrim(PosLinkChecker::UNAVAILABLE, '.').': '.$productName.'.';
    }
}
