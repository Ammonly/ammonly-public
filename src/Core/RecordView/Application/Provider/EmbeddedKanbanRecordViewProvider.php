<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;

/**
 * Mounts `AmmonlyKanbanEngine` as a standalone single-record view scoped to the active parent record
 * (e.g., Kanban board of Project Tasks on a Project record, or Opportunities on a Company record).
 *
 * @package App\Core\RecordView\Application\Provider
 */
final readonly class EmbeddedKanbanRecordViewProvider implements RecordViewProviderInterface
{
    public const string PROVIDER_KEY = 'embedded_kanban';

    public function getProviderKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function getTemplatePath(): string
    {
        return 'engine/partials/kanban_board.twig';
    }

    /** {@inheritdoc} */
    public function getStylesheets(): array
    {
        return ['/assets/engine/kanban/ammonly-kanban.css'];
    }

    /** {@inheritdoc} */
    public function getScripts(): array
    {
        return [
            '/assets/vendor/sortable/sortable.min.js',
            '/assets/engine/kanban/ammonly-kanban-card.js',
            '/assets/engine/kanban/ammonly-kanban.js',
        ];
    }

    /** {@inheritdoc} */
    public function buildViewContext(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $cfg = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $targetModule = isset($cfg['target_module']) && is_string($cfg['target_module']) && $cfg['target_module'] !== ''
            ? $cfg['target_module']
            : $moduleName;

        $relRaw = $cfg['relation_field'] ?? null;
        $relationField = is_string($relRaw) && $relRaw !== '' ? $relRaw : null;
        $hasParentScope = $targetModule !== $moduleName || $relationField !== null;

        return [
            'kanban_force_visible' => true,
            'embed_scope'          => [
                'target_module'    => $targetModule,
                'parent_module'    => $hasParentScope ? $moduleName : null,
                'parent_record_id' => $hasParentScope ? $recordId : null,
                'relation_field'   => $relationField,
                'group_by'         => isset($cfg['group_by']) ? (string) $cfg['group_by'] : null,
                'density'          => 'full',
            ],
        ];
    }
}
