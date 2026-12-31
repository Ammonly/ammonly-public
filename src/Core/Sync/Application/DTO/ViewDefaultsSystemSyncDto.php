<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated System-Plane S2S DTO propagating Panel module view default mutations downward to workload tiers
 * (`PUT /api/v1/system/sync/view-defaults`).
 */
final readonly class ViewDefaultsSystemSyncDto
{
    /**
     * @param array<string, mixed>|null $viewDefaults
     * @param array<string, mixed>|null $cardsSync
     */
    public function __construct(
        #[Data('operation')]
        #[In(['save_defaults', 'clear_overrides'], message: 'Invalid view defaults sync operation.')]
        public string $operation = 'save_defaults',
        #[Data('module_name')]
        #[Regex('/^[a-z0-9_.-]{1,64}$/', message: 'Invalid target module_name.')]
        public string $moduleName = '',
        #[Data('view_defaults')]
        #[Count(max: 20, skipOnEmpty: new WhenNull())]
        public ?array $viewDefaults = null,
        #[Data('cards_sync')]
        #[Count(max: 20, skipOnEmpty: new WhenNull())]
        public ?array $cardsSync = null,
        #[Data('default_view_sync')]
        #[In(
            ['list', 'cards', 'grid', 'calendar', 'kanban', 'gantt', 'tree', 'dashboard'],
            skipOnEmpty: new WhenNull(),
        )]
        public ?string $defaultViewSync = null,
        #[Data('clear_user_overrides')]
        public bool $clearUserOverrides = false,
        #[Data('override_scope')]
        #[In(
            ['all', 'surface', 'fields', 'relations', 'datagrid', 'cards', 'collection'],
            message: 'Invalid override_scope.',
        )]
        public string $overrideScope = 'all',
        #[Data('view_slug')]
        #[Regex('/^[a-z0-9_-]{1,64}$/', skipOnEmpty: new WhenNull())]
        public ?string $viewSlug = null,
    ) {
    }
}
