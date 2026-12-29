<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\PricingLookup\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Catalog\PricingLookup\Domain\Repository\PricingLookupRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service orchestrating CBAC-authorized active tax and discount pricing lookups.
 */
final readonly class UserPricingLookupService
{
    private string $scope;

    public function __construct(
        private PricingLookupRepositoryInterface $repository,
        ?string $prefix = null,
    ) {
        $tier = $prefix !== null ? AppTier::tryFromPrefix($prefix) : null;
        $this->scope = ($tier !== null && $tier->hasCapability('company_isolation')) ? $tier->value : 'user';
    }

    public static function fromSource(object $source, ?string $prefix = null): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof PricingLookupRepositoryInterface) {
            return new self($source, $prefix);
        }

        throw new InvalidArgumentException('Unsupported pricing lookup source.');
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function canLookup(?PermissionGuard $guard, PermissionContext $ctx, string $moduleName): bool
    {
        if ($guard === null) {
            return false;
        }

        return $guard->canView($ctx, $moduleName)
            || $guard->canView($ctx, 'pricing_lookup')
            || $guard->canTool($ctx, 'pricing_lookup');
    }

    /** @return list<array<string, mixed>> */
    public function getActiveTaxes(PermissionContext $ctx): array
    {
        return $this->repository->getActiveTaxes($ctx);
    }

    /** @return list<array<string, mixed>> */
    public function getActiveDiscounts(PermissionContext $ctx): array
    {
        return $this->repository->getActiveDiscounts($ctx);
    }
}
