<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;

/**
 * Exposes public SSO provider button summaries per tier without leaking repository contracts into Web controllers.
 */
final readonly class SsoPublicProviderCatalogService
{
    public function __construct(private ?SsoProviderRepositoryInterface $providerRepository = null)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActivePublicSummaries(int $tierId): array
    {
        if ($this->providerRepository === null) {
            return [];
        }

        return array_values(array_map(
            static fn(SsoProviderConfig $p): array => $p->toPublicSummary(),
            $this->providerRepository->forTierId($tierId)->findActiveProviders()
        ));
    }
}
