<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;
use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Extension Tab Provider for the Live "Synchronization" Audit & Control Tab on CRM and Helpdesk records,
 * resolving supported modules declaratively via `DeclarativeSyncCatalogReaderInterface`.
 */
final readonly class RecordSyncAuditExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    private DeclarativeSyncCatalogReaderInterface $catalogReader;

    public function __construct(
        ?DeclarativeSyncCatalogReaderInterface $catalogReader = null,
    ) {
        $this->catalogReader = $catalogReader ?? new BootstrapSyncCatalogDefaults();
    }

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        $clean = strtolower(trim($moduleName));

        return $clean !== '' && in_array($clean, $this->catalogReader->readAuditTabSupportedModules(), true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        unset($moduleType);
        if (!$this->supports($moduleName)) {
            return [];
        }

        return [
            [
                'id'        => 'record_sync_audit',
                'label'     => 'Synchronization',
                'category'  => 'app',
                'icon'      => 'bi bi-arrow-left-right',
                'partial'   => 'engine/partials/record_sync_audit_container.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail', 'edit'],
            ],
        ];
    }
}
