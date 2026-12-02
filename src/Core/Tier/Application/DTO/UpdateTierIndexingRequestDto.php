<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Type\BooleanType;

/**
 * Validated request DTO for toggling search engine indexing (`is_search_indexable`) on a tier instance.
 *
 * @package App\Core\Tier\Application\DTO
 */
final readonly class UpdateTierIndexingRequestDto
{
    public function __construct(
        #[Data('is_search_indexable')]
        #[Required(emptyCondition: new WhenNull(), message: 'is_search_indexable flag is required.')]
        #[BooleanType(message: 'is_search_indexable must be a boolean value.')]
        public bool|int|string|null $isSearchIndexable = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->isSearchIndexable === true;
    }
}
