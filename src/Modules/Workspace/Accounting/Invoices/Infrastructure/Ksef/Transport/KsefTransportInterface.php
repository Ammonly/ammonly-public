<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Transport port for KSeF API v2.0 HTTP/JSON operations.
 */
interface KsefTransportInterface
{
    /**
     * Executes a KSeF v2 API request against a pre-validated non-production endpoint.
     *
     * @param array<string, string>      $headers
     * @param array<string, mixed>|null  $jsonBody
     * @return array{status: int, body: array<string, mixed>, duration_ms: int}
     */
    public function sendJson(
        string $baseUrl,
        string $method,
        string $endpointPath,
        array $headers = [],
        ?array $jsonBody = null,
    ): array;
}
