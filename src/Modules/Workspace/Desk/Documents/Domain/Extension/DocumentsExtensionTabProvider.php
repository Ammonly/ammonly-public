<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for Documents module (Document Files Tab).
 *
 * @package App\Modules\Workspace\Start\Users\Documents\Domain\Extension
 */
final readonly class DocumentsExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'documents';
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return [
            [
                'id'        => 'document_files',
                'label'     => 'Document Files',
                'category'  => 'app',
                'icon'      => 'bi bi-paperclip',
                'partial'   => 'engine/partials/related_document_files_tab.twig',
                'has_add'   => true,
                'add_title' => 'Add File',
                'views'     => ['detail', 'edit', 'create'],
            ],
        ];
    }
}
