<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves and validates the canonical CRM origin (`scheme://host[:port]`) for extension pairing
 * using `ClientIpResolver` and `TrustedDomainService` to block Host Header Poisoning.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\Service
 */
final readonly class BrowserExtensionOriginResolver
{
    private ClientIpResolver $ipResolver;
    private TrustedDomainService $trustedDomainService;

    public function __construct(
        ?ClientIpResolver $ipResolver = null,
        ?TrustedDomainService $trustedDomainService = null,
    ) {
        $this->ipResolver = $ipResolver ?? ClientIpResolver::fromEnvironment();
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    /**
     * Resolves a validated HTTP(S) origin string (`https://crm.company.local`) or throws `BrowserExtensionException`.
     */
    public function resolveOrigin(ServerRequestInterface $request): string
    {
        $rawHost = strtolower(trim($this->ipResolver->resolveHost($request)));
        if ($rawHost === '' || !$this->trustedDomainService->isHostTrusted($rawHost)) {
            throw BrowserExtensionException::invalidOrigin();
        }

        $isHttps = ClientIpResolver::isHttps($request) || strtolower($request->getUri()->getScheme()) === 'https';
        $scheme = $isHttps ? 'https' : 'http';
        $uriPort = $request->getUri()->getPort();
        if (!str_contains($rawHost, ':') && $uriPort !== null && !in_array($uriPort, [80, 443], true)) {
            $rawHost .= ':' . $uriPort;
        }

        return $scheme . '://' . $rawHost;
    }
}
