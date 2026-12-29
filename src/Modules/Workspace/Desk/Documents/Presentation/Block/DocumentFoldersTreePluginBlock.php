<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Workspace\Desk\Documents\Application\DTO\DocumentFolderSaveDto;

/**
 * Right-Sidebar Document Folders Tree UI Plugin Block (`Documents` Module, `sidebar-right` position).
 *
 * Renders an expandable/collapsible hierarchical folder explorer (`blocks/document_folders_tree.twig`)
 * filtering the `documents` DataGrid in real time across `crm` (`#79`) and `helpdesk` (`#2079`).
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

        $rendered = $this->renderBlockTemplate('blocks/document_folders_tree.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($title);
    }

    private function renderFallbackHtml(string $title): string
    {
        $titleEsc = $this->esc($title);

        return sprintf(
            '<section class="card shadow-sm border-secondary-subtle ammonly-doc-folders-sidebar" '
            . 'data-document-folders-tree="documents" aria-label="%s">'
            . '<div class="card-header py-2 px-3"><span class="fw-semibold">%s</span></div>'
            . '<div class="card-body p-3"></div></section>',
            $titleEsc,
            $titleEsc
        );
    }
}
