<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\DataSource\DynamicDataProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;

/**
 * About Requirements Dynamic Data Provider.
 *
 * Exposes system requirements and runtime environment diagnostics as DataGrid rows.
 *
 * @package App\Modules\Panel\Server\About\Application\DataSource
 */
final readonly class AboutRequirementsDataProvider extends AbstractDiagnosticsDataProvider
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return $moduleName === 'about_requirements';
    }

    /** {@inheritdoc} */
    protected function getDefaultSortColumn(): string
    {
        return 'category';
    }

    /** {@inheritdoc} */
    public function fetchFacetedFilterOptions(
        ModuleMetadata    $module,
        PermissionContext $context
    ): array {
        $rows       = $this->loadRows();
        $categories = [];

        foreach ($rows as $row) {
            $cat = (string) ($row['category'] ?? '');
            if ($cat !== '') {
                $categories[$cat] = ['id' => $cat, 'label' => $cat];
            }
        }

        return [
            'category' => array_values($categories),
            'status'   => [
                ['id' => '1', 'label' => 'Passed (OK)'],
                ['id' => '0', 'label' => 'Failed / Error'],
            ],
        ];
    }

    /**
     * Evaluates diagnostics and returns structured flat rows.
     *
     * @return array<int, array<string, mixed>> List of diagnostic rows.
     */
    protected function loadRows(): array
    {
        $report     = $this->diagnosticsService->runDiagnostics();
        $categories = $report['categories'] ?? [];
        $rows       = [];
        $id         = 1;

        foreach ($categories as $catKey => $catData) {
            if ($catKey === 'security') {
                continue;
            }
            $catLabel = (string) ($catData['label'] ?? $catKey);
            $checks   = $catData['items'] ?? $catData['checks'] ?? [];

            foreach ($checks as $check) {
                $statusPassed = ($check['status'] ?? '') === 'pass';

                $rows[] = [
                    'id'             => $id++,
                    'category'       => $catLabel,
                    'parameter'      => (string) ($check['label'] ?? $check['parameter'] ?? $check['name'] ?? ''),
                    'required_value' => (string) (
                        $check['recommended_value'] ?? $check['required'] ?? $check['minimum_value'] ?? '-'
                    ),
                    'current_value'  => (string) ($check['actual_value'] ?? $check['current'] ?? '-'),
                    'status'         => $statusPassed ? 1 : 0,
                    'recommendation' => (string) (
                        $check['description'] ?? $check['help'] ?? $check['recommendation'] ?? ''
                    ),
                ];
            }
        }

        return $rows;
    }
}
