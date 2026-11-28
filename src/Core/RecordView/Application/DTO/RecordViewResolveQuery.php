<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;

/**
 * Immutable query envelope for resolving the active single-record view state.
 *
 * @package App\Core\RecordView\Application\DTO
 */
final readonly class RecordViewResolveQuery
{
    /**
     * @param array<string, mixed> $record
     * @param array<int, mixed>    $sections
     */
    public function __construct(
        public string $moduleName,
        public int $recordId,
        public array $record,
        public array $sections,
        public RecordModuleLayoutConfig $baseWidgetsConfig,
        public PermissionContext $context,
        public ?string $requestedViewSlug = null,
        public ?string $tablePrefix = null,
        public ?string $level = null,
    ) {
    }
}
