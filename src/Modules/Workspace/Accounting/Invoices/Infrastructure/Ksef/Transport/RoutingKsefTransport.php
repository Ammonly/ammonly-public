<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Transport;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefEnvironmentSafetyGuard;
use PDO;

/**
 * Routes KSeF v2 requests either to the zero-network `LocalMockKsefTransport` (`mock://`)
 * or to the SSRF-pinned HTTPS `HttpKsefTransport` (`test` / `demo` / unlocked `prod`).
 */
final readonly class RoutingKsefTransport implements KsefTransportInterface
{
    private KsefTransportInterface $mockTransport;
    private KsefTransportInterface $httpTransport;

    public function __construct(
        ?PDO $pdo = null,
        ?KsefTransportInterface $mockTransport = null,
        ?KsefTransportInterface $httpTransport = null,
    ) {
        $this->mockTransport = $mockTransport ?? new LocalMockKsefTransport($pdo);
        $this->httpTransport = $httpTransport ?? new HttpKsefTransport();
    }

    /** {@inheritdoc} */
    public function sendJson(
        string $baseUrl,
        string $method,
        string $endpointPath,
        array $headers = [],
        ?array $jsonBody = null,
    ): array {
        $trimmed = strtolower(trim($baseUrl));
        $isMock = $trimmed === ''
            || str_starts_with($trimmed, 'mock://')
            || $trimmed === strtolower(KsefEnvironmentSafetyGuard::LOCAL_MOCK_BASE_URL);
        if ($isMock) {
            return $this->mockTransport->sendJson($baseUrl, $method, $endpointPath, $headers, $jsonBody);
        }

        return $this->httpTransport->sendJson($baseUrl, $method, $endpointPath, $headers, $jsonBody);
    }
}
