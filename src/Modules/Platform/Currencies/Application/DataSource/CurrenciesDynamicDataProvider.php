<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\About\Application\DataSource\AbstractInMemoryDataProvider;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;

/**
 * Dynamic Data Provider for Currencies module in DataGrid.
 */
final readonly class CurrenciesDynamicDataProvider extends AbstractInMemoryDataProvider
{
    private const string MODULE_NAME = 'currencies';

    public function __construct(
        private CurrencyRepositoryInterface $currencyRepository
    ) {
    }

    public function supports(string $moduleName): bool
    {
        return $moduleName === self::MODULE_NAME;
    }

    protected function getDefaultSortColumn(): string
    {
        return 'sort_order';
    }

    protected function loadRows(): array
    {
        $entities = $this->currencyRepository->findAll();
        $rows = [];
        foreach ($entities as $currency) {
            $rows[] = $currency->toArray();
        }

        return $rows;
    }

    public function fetchFacetedFilterOptions(
        ModuleMetadata $module,
        PermissionContext $context
    ): array {
        return [
            'is_active' => [
                ['id' => '1', 'label' => 'Active'],
                ['id' => '0', 'label' => 'Inactive'],
            ],
            'is_base' => [
                ['id' => '1', 'label' => 'Base currency'],
                ['id' => '0', 'label' => 'Foreign currency'],
            ],
        ];
    }
}
