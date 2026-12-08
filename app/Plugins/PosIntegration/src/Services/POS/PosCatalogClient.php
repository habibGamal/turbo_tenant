<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services\POS;

use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\DTOs\PosIntegrationConfig;
use App\Plugins\PosIntegration\src\Exceptions\PosMasterUnavailable;
use App\Support\Network\PublicEndpointGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the product catalog endpoints of ONE POS, given its base URL and X-Api-Key.
 *
 * HttpPosMasterClient uses it for the products source branch (or the legacy repository
 * setting); the POS-link grid uses it for each branch's own POS.
 */
final class PosCatalogClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey = '',
    ) {}

    /**
     * The POS of a branch: its link and POS API key.
     */
    public static function forBranch(Branch $branch): self
    {
        return new self((string) $branch->link, (string) $branch->getAttribute('pos_api_key'));
    }

    /**
     * The POS that owns the catalog: the products source branch, else the legacy repository
     * settings (resolved into PosIntegrationConfig).
     */
    public static function forSource(): self
    {
        $config = app(PosIntegrationConfig::class);

        return new self($config->masterRepoUrl, $config->masterApiKey);
    }

    public function isConfigured(): bool
    {
        return mb_trim($this->baseUrl) !== '';
    }

    /**
     * Categories with their products ({id, name, productRef, type}).
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws PosMasterUnavailable
     */
    public function getAllProductReferences(): array
    {
        return $this->fetch('/api/all-products-refs-master', [], 5);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     *
     * @throws PosMasterUnavailable
     */
    public function fetch(string $path, array $query = [], int $timeout = 5): array
    {
        if (! $this->isConfigured()) {
            throw new PosMasterUnavailable(__('pos-integration::messages.master_unavailable'));
        }

        $queryString = [];
        foreach ($query as $key => $value) {
            $formattedValue = is_array($value) ? ','.implode(',', $value) : (string) $value;
            $queryString[] = $key.'='.$formattedValue;
        }

        $url = mb_rtrim(mb_trim($this->baseUrl), '/').$path.(! empty($queryString) ? '?'.implode('&', $queryString) : '');

        try {
            (new PublicEndpointGuard())->guard($url);

            // The POS answers 401 without its key.
            $headers = $this->apiKey !== '' ? ['X-Api-Key' => $this->apiKey] : [];

            $response = Http::withHeaders($headers)->timeout($timeout)->connectTimeout(3)->get($url);
        } catch (Throwable $e) {
            Log::error('POS catalog request failed', ['path' => $path, 'query' => $query, 'error' => $e->getMessage()]);

            throw new PosMasterUnavailable(__('pos-integration::messages.master_unavailable'), 0, $e);
        }

        if (! $response->successful()) {
            Log::error('POS catalog returned an error', ['path' => $path, 'query' => $query, 'status' => $response->status()]);

            throw new PosMasterUnavailable(__('pos-integration::messages.master_unavailable'));
        }

        return (array) $response->json();
    }
}
