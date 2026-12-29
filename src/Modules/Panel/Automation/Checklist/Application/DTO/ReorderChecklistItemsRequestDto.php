<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for bulk-reordering Checklist items inside the visual Designer.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\DTO
 */
final readonly class ReorderChecklistItemsRequestDto
{
    /**
     * @param list<array{id: int, sort_order: int, stage_value?: string, parent_id?: ?int}> $items
     */
    public function __construct(
        #[Required(message: 'Target module is required.')]
        #[Regex(pattern: '/^[a-z0-9_]{1,64}$/', message: 'Target module contains invalid characters.')]
        public string $targetModule = '',
        public array $items = [],
    ) {
    }
}
