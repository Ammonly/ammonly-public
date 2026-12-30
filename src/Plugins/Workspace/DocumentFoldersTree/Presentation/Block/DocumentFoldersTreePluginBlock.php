<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\DocumentFoldersTree\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Workspace\Desk\Documents\Application\DTO\DocumentFolderSaveDto;

/**
 * Right-Sidebar Document Folders Tree Page Plugin (`sidebar-right` / `workspace-left` position).
 */
final readonly class DocumentFoldersTreePluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getDisplayConditions(): array
    {
        return ['modules' => ['documents'], 'view_types' => ['list']];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'default', 'chrome' => 'raw'];
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'wcag'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $currentModule = strtolower(trim((string) ($options['current_module'] ?? '')));
        $viewType = strtolower(trim((string) ($options['view_type'] ?? '')));
        if (
            $currentModule !== 'documents'
            || $viewType !== 'list'
            || !$this->isTierModuleEnabled('documents', $options)
        ) {
            return '';
        }

        $title = trim((string) ($options['title'] ?? ''));
        if ($title === '' || $title === 'Document Folders') {
            $title = $this->translate('doc_folders_title', 'Document Folders');
        }

        $positionCode = strtolower(trim((string) ($options['position_code'] ?? 'sidebar-right')));
        $side = in_array($positionCode, ['workspace-left', 'sidebar-left'], true) ? 'left' : 'right';

        $viewData = [
            'variant'        => $this->resolveVariant($options),
            'module_name'    => 'documents',
            'title'          => $title,
            'side'           => $side,
            'show_header'    => !(bool) ($options['show_title'] ?? false),
            'base_path'      => rtrim((string) ($options['base_path'] ?? ''), '/'),
            'is_wcag'        => $this->isWcag($options),
            'allowed_colors' => DocumentFolderSaveDto::ALLOWED_COLORS,
        ];

        $this->registerCompanionTemplate(
            $options,
            'modal_document_folder_editor',
            'blocks/document_folders_modal.twig',
            $viewData
        );

        return $this->renderPluginTemplate(
            'document_folders_tree',
            $viewData,
            'blocks/document_folders_tree.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
