<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Settings\Infrastructure\Repository\SqlTierIntegrationConfigRepository;
use PDO;

/**
 * Application-layer availability gate for Storefront `#80 Integrations` and catalog feeds
 * (`ceneo_feed`, `google_merchant_feed`, `ai_commerce_feed`, `ksef_v2`, `vies_vat`, `indexnow`).
 *
 * Keeps Presentation controllers completely isolated from `PDO` and `Sql*Repository` while
 * enforcing fail-closed (`inactive` by default) semantics.
 */
final readonly class CmsIntegrationAvailabilityService
{
    /**
     * @param array<string, bool> $driverOverrides
     */
    public function __construct(
        private ?SqlTierIntegrationConfigRepository $repository = null,
        private array $driverOverrides = []
    ) {
    }

    public static function fromPdo(?PDO $pdo): self
    {
        return new self($pdo !== null ? new SqlTierIntegrationConfigRepository($pdo) : null);
    }

    public function isActive(string $driver): bool
    {
        $clean = trim($driver);
        if ($clean === '') {
            return false;
        }
        if (array_key_exists($clean, $this->driverOverrides)) {
            return $this->driverOverrides[$clean];
        }

        return $this->repository?->isDriverActive($clean) ?? false;
    }
}
