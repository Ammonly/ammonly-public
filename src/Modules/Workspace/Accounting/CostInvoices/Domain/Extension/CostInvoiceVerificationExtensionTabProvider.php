<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Registers the Source Document & Verification split-preview tab on `#72 cost_invoices` detail/edit views.
 */
final readonly class CostInvoiceVerificationExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'cost_invoices';
    }

    public function getTabs(string $moduleName, string $moduleType): array
    {
        unset($moduleName, $moduleType);

        return [
            [
                'id'                  => 'cost_invoice_verification',
                'label'               => 'cost_verification_tab_label',
                'category'            => 'invoices',
                'icon'                => 'bi bi-file-earmark-check',
                'partial'             => 'engine/partials/cost_invoice_verification_tab.twig',
                'has_add'             => false,
                'add_title'           => '',
                'views'               => ['detail', 'edit'],
                'available_on_create' => false,
            ],
        ];
    }
}
