<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services;

use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\DTOs\PosIntegrationConfig;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\PosMasterClient;
use App\Plugins\PosIntegration\src\Services\POS\PosCatalogClient;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * POS items to choose from in the link grid, per POS: the products source branch (the
 * «كل الفروع» row) or one branch's own POS. Each catalog is cached for a few minutes per
 * tenant; an unreachable POS is remembered for a short time so a dead branch never slows
 * down or breaks the form.
 */
final class PosCatalogOptions
{
    private const int TTL_SECONDS = 300;

    private const int FAILURE_TTL_SECONDS = 60;

    /** @var array<string, array{options: array<string, string>, reachable: bool}> */
    private array $memo = [];

    /**
     * Options of the products source (every branch).
     *
     * @return array{options: array<string, string>, reachable: bool}
     */
    public function forSource(): array
    {
        $config = app(PosIntegrationConfig::class);

        return $this->load(
            'source:'.md5($config->masterRepoUrl.'|'.$config->masterApiKey),
            fn (): array => app(PosMasterClient::class)->getAllProductReferences(),
        );
    }

    /**
     * Options of one branch's POS.
     *
     * @return array{options: array<string, string>, reachable: bool}
     */
    public function forBranch(Branch $branch): array
    {
        return $this->load(
            'branch:'.$branch->getKey().':'.md5((string) $branch->link.'|'.(string) $branch->getAttribute('pos_api_key')),
            fn (): array => PosCatalogClient::forBranch($branch)->getAllProductReferences(),
        );
    }

    /**
     * Forget cached catalogs (used by tests).
     */
    public function flush(): void
    {
        $this->memo = [];
    }

    public function label(string $name, string $ref): string
    {
        return mb_trim($name) === '' ? $ref : $name.' · '.$ref;
    }

    /**
     * @param  callable(): array<int, array<string, mixed>>  $fetch
     * @return array{options: array<string, string>, reachable: bool}
     */
    private function load(string $scope, callable $fetch): array
    {
        $key = 'pos-catalog-options:'.(string) (tenant()?->getTenantKey() ?? 'central').':'.$scope;

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['options'], $cached['reachable'])) {
            return $this->memo[$key] = $cached;
        }

        try {
            $result = ['options' => $this->flatten($fetch()), 'reachable' => true];
            Cache::put($key, $result, self::TTL_SECONDS);
        } catch (Throwable) {
            $result = ['options' => [], 'reachable' => false];
            Cache::put($key, $result, self::FAILURE_TTL_SECONDS);
        }

        return $this->memo[$key] = $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<string, string> ref => «الاسم · الرقم»
     */
    private function flatten(array $categories): array
    {
        $options = [];

        foreach ($categories as $category) {
            $products = is_array($category['products'] ?? null) ? $category['products'] : [];

            foreach ($products as $product) {
                $ref = (string) ($product['productRef'] ?? $product['posRef'] ?? '');
                if ($ref === '') {
                    continue;
                }

                $options[$ref] ??= $this->label((string) ($product['name'] ?? ''), $ref);
            }
        }

        return $options;
    }
}
