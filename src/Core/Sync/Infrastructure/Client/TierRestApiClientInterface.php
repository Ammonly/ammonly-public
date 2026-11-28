<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;

/**
 * Interface for cross-tier REST API client.
 */
interface TierRestApiClientInterface
{
    /**
     * Executes GET request to tier REST API endpoint.
     *
     * @param string               $endpoint    API path.
     * @param array<string, mixed> $queryParams Optional URL query parameters.
     * @param string|null          $traceId     Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function get(string $endpoint, array $queryParams = [], ?string $traceId = null): TierApiResponse;

    /**
     * Executes POST request to tier REST API endpoint.
     *
     * @param string               $endpoint API path.
     * @param array<string, mixed> $payload  JSON request payload.
     * @param string|null          $traceId  Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function post(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse;

    /**
     * Executes PUT request to tier REST API endpoint.
     *
     * @param string               $endpoint API path.
     * @param array<string, mixed> $payload  JSON request payload.
     * @param string|null          $traceId  Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function put(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse;

    /**
     * Executes DELETE request to tier REST API endpoint.
     *
     * @param string      $endpoint API path.
     * @param string|null $traceId  Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function delete(string $endpoint, ?string $traceId = null): TierApiResponse;
}
