<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\DataMapping\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated DTO for saving Data Mapping configuration rules.
 *
 * @package App\Modules\Panel\System\DataMapping\Application\DTO
 */
final readonly class SaveDataMappingRequestDto
{
    /**
     * @param array<string, mixed> $rules
     */
    public function __construct(
        #[Number(min: 1, lessThanMinMessage: 'Source module ID must be positive.')]
        public int $sourceModuleId = 0,
        #[Number(min: 1, lessThanMinMessage: 'Target module ID must be positive.')]
        public int $targetModuleId = 0,
        #[Length(max: 255)]
        public string $mappingName = 'Data Mapping',
        public bool|int|string $copyInventoryItems = false,
        public array $rules = [],
    ) {
    }

    public function shouldCopyInventory(): bool
    {
        if (is_bool($this->copyInventoryItems)) {
            return $this->copyInventoryItems;
        }
        if (is_int($this->copyInventoryItems)) {
            return $this->copyInventoryItems === 1;
        }

        return filter_var(trim($this->copyInventoryItems), FILTER_VALIDATE_BOOLEAN);
    }
}
