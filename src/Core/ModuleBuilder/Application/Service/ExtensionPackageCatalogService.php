<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\ExtensionPackageCatalogLoader;
use App\Core\Module\Domain\Contract\ExtensionManifestInterface;
use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;
use App\Core\Module\Domain\Contract\TemplatePackageManifestInterface;

/**
 * Discovers, filters, paginates, and serializes installed core/custom modules and extension packages.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ExtensionPackageCatalogService
{
    private ExtensionPackageCatalogLoader $loader;
    private string $modulesRoot;
    private string $packagesRoot;

    public function __construct(
        ?ExtensionPackageCatalogLoader $loader = null,
        ?string $modulesRoot = null,
        ?string $packagesRoot = null,
    ) {
        $this->loader = $loader ?? new ExtensionPackageCatalogLoader();
        $this->modulesRoot = $modulesRoot ?? dirname(__DIR__, 4) . '/Modules';
        $this->packagesRoot = $packagesRoot ?? dirname(__DIR__, 5) . '/resources/packages';
    }

    /**
     * Lists discovered extension packages matching optional module/type filters with bounded pagination.
     *
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     limit: int
     * }
     */
    public function listPackages(
        string $filterModule = '',
        string $filterType = '',
        int $page = 1,
        int $limit = 25,
    ): array {
        $cleanModule = strtolower(trim($filterModule));
        $cleanType = strtolower(trim($filterType));
        $boundedPage = max(1, $page);
        $boundedLimit = max(1, min(100, $limit));

        $manifests = $this->loader->discoverAllExtensions($this->modulesRoot, $this->packagesRoot);
        $rows = $this->buildExtensionPackageRows(array_values($manifests), $cleanModule, $cleanType);
        $total = count($rows);
        $paged = array_slice($rows, ($boundedPage - 1) * $boundedLimit, $boundedLimit);

        return [
            'rows'    => $paged,
            'records' => $paged,
            'total'   => $total,
            'page'    => $boundedPage,
            'limit'   => $boundedLimit,
        ];
    }

    /**
     * @param list<ExtensionManifestInterface> $manifests
     * @return list<array<string, mixed>>
     */
    private function buildExtensionPackageRows(array $manifests, string $filterModule, string $filterType): array
    {
        $rows = [];
        $index = 1;
        foreach ($manifests as $manifest) {
            $name = strtolower($manifest->getName());
            $type = strtolower($manifest->getType());
            if (($filterModule !== '' && $name !== $filterModule) || ($filterType !== '' && $type !== $filterType)) {
                continue;
            }
            $rows[] = $this->serializeExtensionManifest($manifest, $index++);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function serializeExtensionManifest(ExtensionManifestInterface $manifest, int $id): array
    {
        $row = [
            'id'               => $id,
            'name'             => $manifest->getName(),
            'label'            => $manifest->getLabel(),
            'type'             => $manifest->getType(),
            'version'          => $manifest->getVersion(),
            'allowed_profiles' => $manifest->getAllowedProfiles(),
            'is_active'        => 1,
        ];
        if ($manifest instanceof LanguagePackageManifestInterface) {
            $row['code'] = $manifest->getLanguageCode();
            $row['locale'] = $manifest->getLocale();
            $row['native_name'] = $manifest->getNativeName();
            $row['direction'] = $manifest->getDirection();
            $row['is_active'] = $manifest->isActive() ? 1 : 0;
        } elseif ($manifest instanceof TemplatePackageManifestInterface) {
            $row['theme_name'] = $manifest->getThemeName();
            $row['regions'] = $manifest->getRegions();
        }

        return $row;
    }
}
