<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Discount\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Discount\Application\DTO\DiscountRateDto;
use App\Modules\Discount\Domain\Model\DiscountRate;
use App\Modules\Discount\Domain\Repository\DiscountRepositoryInterface;
use App\Modules\Discount\Domain\ValueObject\DiscountType;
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

        $discountRate = new DiscountRate(
            id: $dto->id,
            discountCode: $dto->discountCode,
            discountName: $dto->discountName,
            discountType: DiscountType::from($dto->discountType),
            discountValue: $dto->discountValue,
            isDefault: $dto->isDefault,
            isActive: $dto->isActive,
            owner: $owner,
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
