<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Discounts\Application\DTO\DiscountRateDto;
use App\Modules\Panel\Finance\Discounts\Domain\Model\DiscountRate;
use App\Modules\Panel\Finance\Discounts\Domain\Repository\DiscountRepositoryInterface;
use App\Modules\Panel\Finance\Discounts\Domain\ValueObject\DiscountType;
use InvalidArgumentException;

/**
 * Application service orchestrating discount management use cases.
 */
final readonly class DiscountApplicationService
{
    /**
     * DiscountApplicationService constructor.
     */
    public function __construct(
        private DiscountRepositoryInterface $discountRepository
    ) {
    }

    /**
     * List all discount rates.
     *
     * @param array<string, mixed> $filters Optional filter parameters.
     * @return DiscountRate[]
     */
    public function getDiscounts(array $filters = []): array
    {
        return $this->discountRepository->findAll($filters);
    }

    /**
     * Find single discount rate by ID.
     */
    public function getDiscount(int $id): ?DiscountRate
    {
        return $this->discountRepository->findById($id);
    }

    /**
     * Save discount rate from DTO.
     */
    public function saveDiscount(DiscountRateDto $dto, int $owner = 1): DiscountRate
    {
        if ($dto->discountCode === '' || $dto->discountName === '') {
            throw new InvalidArgumentException('Discount code and name are required.');
        }
        $type = DiscountType::tryFrom($dto->discountType);
        if ($type === null) {
            throw new InvalidArgumentException('Invalid discount type.');
        }
        if (
            !is_finite($dto->discountValue)
            || $dto->discountValue < 0.0
            || ($type === DiscountType::PERCENT && $dto->discountValue > 100.0)
        ) {
            throw new InvalidArgumentException('Discount value is out of allowed range.');
        }

        $discountRate = new DiscountRate(
            id: ($dto->id !== null && $dto->id > 0) ? $dto->id : null,
            discountCode: $dto->discountCode,
            discountName: $dto->discountName,
            discountType: $type,
            discountValue: $dto->discountValue,
            isDefault: $dto->isDefault,
            isActive: $dto->isActive,
            owner: max(1, $owner),
        );

        return $this->discountRepository->save($discountRate);
    }

    /**
     * Delete discount rate by ID.
     */
    public function deleteDiscount(int $id): bool
    {
        return $this->discountRepository->delete($id);
    }

    /**
     * Find default discount rate.
     */
    public function findDefault(): ?DiscountRate
    {
        return $this->discountRepository->findDefault();
    }
}
