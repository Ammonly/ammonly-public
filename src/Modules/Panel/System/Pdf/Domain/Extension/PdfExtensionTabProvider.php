<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for PDF Templates.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Extension
 */
final readonly class PdfExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'pdf_templates';
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        if (!$this->supports($moduleName)) {
            return [];
        }

        return [
            [
                'id'        => 'pdf_preview',
                'label'     => 'Template Preview',
                'category'  => 'app',
                'icon'      => 'bi bi-file-earmark-pdf',
                'partial'   => 'engine/partials/pdf_preview_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
        ];
    }
}
