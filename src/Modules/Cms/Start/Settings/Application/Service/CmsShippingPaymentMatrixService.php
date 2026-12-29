<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Checkout\Domain\Repository\CmsShippingAndPaymentMethodRepositoryInterface;

/**
 * Application service providing active shipping rates and payment methods for storefront matrix blocks.
 */
final readonly class CmsShippingPaymentMatrixService
{
    private CmsShippingAndPaymentMethodRepositoryInterface $repository;

    public function __construct(?CmsShippingAndPaymentMethodRepositoryInterface $repository = null)
    {
        $this->repository = $repository ?? CmsConfigService::createDefaultMethodRepository();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveShippingMethods(bool $includeRates = true): array
    {
        return $this->repository->findActiveShippingMethods($includeRates);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActivePaymentMethods(): array
    {
        return $this->repository->findActivePaymentMethods();
    }
}
