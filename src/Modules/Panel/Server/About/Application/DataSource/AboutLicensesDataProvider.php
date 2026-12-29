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
use App\Modules\Panel\Server\About\Application\Service\ComposerPackagesLoader;

/**
 * About Licenses Dynamic Data Provider.
 *
 * Provides in-memory Composer packages DataGrid dataset with filtering, sorting, and pagination.
 *
 * @package App\Modules\Panel\Server\About\Application\DataSource
 */
final readonly class AboutLicensesDataProvider extends AbstractInMemoryDataProvider
{
    /**
     * AboutLicensesDataProvider constructor.
     *
     * @param string|null $installedJsonPath Optional explicit path to installed.json.
     */
    public function __construct(
        private ?string $installedJsonPath = null
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return $moduleName === 'about_licenses' || $moduleName === 'about_libraries';
    }

    /** {@inheritdoc} */
    protected function getDefaultSortColumn(): string
    {
        return 'name';
    }

    /** {@inheritdoc} */
    protected function loadRows(): array
    {
        return ComposerPackagesLoader::load($this->installedJsonPath);
    }

    /** {@inheritdoc} */
    protected function matchFilter(array $row, string $column, string $filterValue): bool
    {
        return ComposerPackagesLoader::matchPackageFilter($row, $column, $filterValue);
    }

    /** {@inheritdoc} */
    public function fetchFacetedFilterOptions(
        ModuleMetadata    $module,
        PermissionContext $context
    ): array {
        $packages = $this->loadRows();
        $licenses = [];
        $types    = [];

        foreach ($packages as $pkg) {
            $lic = (string) ($pkg['license'] ?? '');
            if ($lic !== '') {
                $licenses[$lic] = ['id' => $lic, 'label' => $lic];
            }
            $typ = (string) ($pkg['type'] ?? '');
            if ($typ !== '') {
                $types[$typ] = ['id' => $typ, 'label' => $typ];
            }
        }

        return [
            'license' => array_values($licenses),
            'type'    => array_values($types),
        ];
    }
}
