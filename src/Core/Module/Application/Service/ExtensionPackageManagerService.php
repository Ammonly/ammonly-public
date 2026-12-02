<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Contract\ExtensionManifestInterface;
use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;
use App\Core\Module\Domain\Contract\TemplatePackageManifestInterface;
use App\Core\Module\Domain\Model\LanguagePackageManifest;
use App\Core\Module\Domain\Repository\ExtensionPackageRepositoryInterface;
use App\Core\Module\Infrastructure\Repository\SqlExtensionPackageRepository;
use PDO;

/**
 * Unified extension package installer, discovery, and exporter.
 *
 * Installs concrete templates and language packs strictly as CRUD records in
 * `view_templates` and `system_languages`, never creating separate module rows.
 */
final readonly class ExtensionPackageManagerService
{
    public const string SYSTEM_LANGUAGES_MODULE_NAME = 'system_languages';
    public const string VIEW_TEMPLATES_MODULE_NAME = 'view_templates';
    private const string DEFAULT_VERSION = '1.0.0';

    private ExtensionPackageRepositoryInterface $repository;
    private ExtensionPackageCatalogLoader $catalogLoader;
    private ?PDO $pdo;

    public function __construct(
        PDO|ExtensionPackageRepositoryInterface $repositoryOrPdo,
        ModuleManifestLoader|ExtensionPackageCatalogLoader|null $loader = null,
        ?string $tablePrefix = null,
    ) {
        $this->pdo = $repositoryOrPdo instanceof PDO ? $repositoryOrPdo : null;
        $this->repository = $repositoryOrPdo instanceof ExtensionPackageRepositoryInterface
            ? $repositoryOrPdo
            : new SqlExtensionPackageRepository($repositoryOrPdo, $tablePrefix);
        $this->catalogLoader = $loader instanceof ExtensionPackageCatalogLoader
            ? $loader
            : new ExtensionPackageCatalogLoader($loader ?? new ModuleManifestLoader());
    }

    /** @return list<array<string, mixed>> */
    public function discoverPackages(string $packagesRoot): array
    {
        $packages = [];
        foreach ($this->catalogLoader->discoverPackages($packagesRoot) as $manifest) {
            $packages[] = $this->serializeManifestSummary($manifest);
        }

        return $packages;
    }

    /**
     * @return array{package_name: string, package_type: string, module_id: int, target_id: int, imported_items: int}
     */
    public function installManifest(ExtensionManifestInterface $manifest, int $userId = 1): array
    {
        if ($manifest instanceof LanguagePackageManifestInterface) {
            return $this->installLanguagePackage($manifest, $userId);
        }
        if ($manifest instanceof TemplatePackageManifestInterface) {
            return $this->installTemplatePackage($manifest, $userId);
        }
        $isCrud = $manifest instanceof CrudModuleManifestInterface;
        $moduleId = $isCrud ? $this->repository->registerCrudModule($manifest, $userId) : 0;
        if ($isCrud && $moduleId > 0 && $this->pdo !== null) {
            $target = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($manifest->getTier())
                ?? \App\Core\Tier\Domain\Model\AppTier::from('panel');
            \App\Core\Api\Application\Security\ControlPlaneMutationObserver::fromPdo($this->pdo)->recordMutation(
                'extension_package', $moduleId, 'extension.install',
                ['package_name' => $manifest->getName(), 'version' => $manifest->getVersion()], $target, null, true
            );
        }

        return [
            'package_name' => $manifest->getName(), 'package_type' => $manifest->getType(),
            'module_id' => $moduleId, 'target_id' => $moduleId, 'imported_items' => $isCrud ? 1 : 0,
        ];
    }

    /**
     * @param array<string, mixed> $manifestData @param array<string, mixed> $payload
     * @return array{package_name: string, package_type: string, module_id: int, target_id: int, imported_items: int}
     */
    public function installFromData(array $manifestData, array $payload = [], int $userId = 1): array
    {
        $manifest = $this->catalogLoader->loadFromArray($manifestData, 'package_install');
        $result = $this->installManifest($manifest, $userId);
        if ($manifest instanceof TemplatePackageManifestInterface && !empty($payload['view_templates'])) {
            /** @var list<array<string, mixed>> $templates */
            $templates = is_array($payload['view_templates']) ? array_values($payload['view_templates']) : [];
            $result['imported_items'] += $this->repository->upsertViewTemplates(
                $manifest->getName(), $templates, $userId, $manifest->getVersion()
            );
        }

        return $result;
    }

    /**
     * @param list<string> $templateFilter @param list<string> $languageFilter
     * @return array{templates_installed: int, view_templates_imported: int, languages_installed: int}
     */
    public function installBaselinePackages(
        string $packagesRoot, array $templateFilter = [], array $languageFilter = [],
        int $userId = 1, ?string $targetProfile = null,
    ): array {
        $summary = ['templates_installed' => 0, 'view_templates_imported' => 0, 'languages_installed' => 0];
        $normTemplates = array_map(static fn(string $v): string => strtolower(trim($v)), $templateFilter);
        $normLanguages = array_map(static fn(string $v): string => strtolower(trim($v)), $languageFilter);
        $normProfile = $targetProfile !== null ? strtolower(trim($targetProfile)) : '';

        $manifests = $this->catalogLoader->discoverPackages($packagesRoot);
        $startedTx = $this->pdo !== null && !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            foreach ($manifests as $manifest) {
                if ($normProfile !== '' && !$this->isAllowedForProfile($manifest, $normProfile)) {
                    continue;
                }
                $this->applyBaselineManifest($manifest, $normTemplates, $normLanguages, $userId, $summary);
            }
            if ($startedTx && $this->pdo !== null && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($startedTx && $this->pdo !== null && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $summary;
    }

    /**
     * @param list<string> $normTemplates
     * @param list<string> $normLanguages
     * @param array{templates_installed: int, view_templates_imported: int, languages_installed: int} $summary
     */
    private function applyBaselineManifest(
        ExtensionManifestInterface $manifest,
        array $normTemplates,
        array $normLanguages,
        int $userId,
        array &$summary,
    ): void {
        if ($manifest instanceof TemplatePackageManifestInterface) {
            if ($this->matchesTemplateFilter($manifest, $normTemplates)) {
                $res = $this->installTemplatePackage($manifest, $userId);
                ++$summary['templates_installed'];
                $summary['view_templates_imported'] += $res['imported_items'];
            }
            return;
        }
        if (
            $manifest instanceof LanguagePackageManifestInterface
            && $this->matchesLanguageFilter($manifest, $normLanguages)
        ) {
            $effective = ($normLanguages !== [] && $manifest instanceof LanguagePackageManifest)
                ? $manifest->withActive(true)
                : $manifest;
            $this->installLanguagePackage($effective, $userId);
            ++$summary['languages_installed'];
        }
    }

    private function isAllowedForProfile(ExtensionManifestInterface $manifest, string $profile): bool
    {
        $allowed = array_values(array_filter(array_map(
            static fn(string $p): string => strtolower(trim($p)),
            $manifest->getAllowedProfiles()
        )));
        if ($allowed === [] || in_array('all', $allowed, true) || in_array('*', $allowed, true)) {
            return true;
        }
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($profile);
        $isStorefront = $tier !== null
            && \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($tier, 'storefront');
        $matchesCapability = $tier !== null && (
            (in_array('@non_storefront', $allowed, true) && !$isStorefront)
            || (in_array('@storefront', $allowed, true) && $isStorefront)
        );

        return $matchesCapability
            || in_array($profile, $allowed, true)
            || ($tier !== null && in_array($tier->value, $allowed, true));
    }

    /** @return array<string, mixed> */
    public function exportPackage(string $packageType, string $identifier): array
    {
        $normalizedType = strtolower(trim($packageType));
        if ($normalizedType === 'language') {
            return $this->exportLanguagePackage($identifier);
        }
        if ($normalizedType === 'template' || $normalizedType === 'layout') {
            return $this->exportTemplatePackage($identifier);
        }

        return $this->exportModulePackage($identifier);
    }

    /**
     * @return array{package_name: string, package_type: string, module_id: int, target_id: int, imported_items: int}
     */
    private function installLanguagePackage(LanguagePackageManifestInterface $manifest, int $userId): array
    {
        $targetId = $this->repository->upsertLanguageRecord($manifest, $userId);
        $associations = $manifest->getAssociations();
        if ($associations !== []) {
            $this->repository->upsertLanguageAssociations($associations);
        }

        return [
            'package_name' => $manifest->getName(),
            'package_type' => 'language',
            'module_id' => $this->resolvePackageOwnerModuleId(self::SYSTEM_LANGUAGES_MODULE_NAME),
            'target_id' => $targetId,
            'imported_items' => 1,
        ];
    }

    /**
     * @return array{package_name: string, package_type: string, module_id: int, target_id: int, imported_items: int}
     */
    private function installTemplatePackage(TemplatePackageManifestInterface $manifest, int $userId): array
    {
        $regionCount = $this->repository->upsertThemeRegions($manifest, $userId);
        $assignments = $manifest->getAssignments();
        if ($assignments !== []) {
            $this->repository->upsertLayoutAssignments($assignments, $userId);
        }
        $templates = $manifest->getViewTemplates();
        $imported = $templates !== []
            ? $this->repository->upsertViewTemplates(
                $manifest->getName(),
                $templates,
                $userId,
                $manifest->getVersion()
            )
            : 0;

        return [
            'package_name' => $manifest->getName(),
            'package_type' => 'template',
            'module_id' => $this->resolvePackageOwnerModuleId(self::VIEW_TEMPLATES_MODULE_NAME),
            'target_id' => $regionCount,
            'imported_items' => $imported,
        ];
    }

    private function resolvePackageOwnerModuleId(string $moduleName): int
    {
        $record = $this->repository->findModuleRecordByName($moduleName);
        $id = $record['id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : 0;
    }

    /**
     * @param list<string> $filter
     */
    private function matchesTemplateFilter(TemplatePackageManifestInterface $manifest, array $filter): bool
    {
        if ($filter === []) {
            return true;
        }
        $candidates = [strtolower($manifest->getName()), strtolower($manifest->getThemeName())];

        return array_any($candidates, static fn(string $c): bool => in_array($c, $filter, true));
    }

    /**
     * @param list<string> $filter
     */
    private function matchesLanguageFilter(LanguagePackageManifestInterface $manifest, array $filter): bool
    {
        if ($filter === []) {
            return true;
        }
        $candidates = [
            strtolower($manifest->getLanguageCode()),
            strtolower($manifest->getName()),
            strtolower($manifest->getLocale()),
        ];

        return array_any($candidates, static fn(string $c): bool => in_array($c, $filter, true));
    }

    /** @return array<string, mixed> */
    private function exportLanguagePackage(string $code): array
    {
        $row = $this->repository->findLanguagePackageRecord($code);
        if ($row === null) {
            return ['manifest' => [], 'data' => []];
        }

        $langCode = (string) ($row['code'] ?? $code);

        return [
            'manifest' => [
                'name' => (string) ($row['package_name'] ?? ('language_' . $langCode)),
                'type' => 'language',
                'code' => $langCode,
                'label' => (string) ($row['name'] ?? $langCode),
                'native_name' => (string) ($row['native_name'] ?? $row['name'] ?? $langCode),
                'locale' => (string) ($row['locale'] ?? ($langCode . '_' . strtoupper($langCode))),
                'direction' => (string) ($row['direction'] ?? 'ltr'),
                'version' => (string) ($row['version'] ?? self::DEFAULT_VERSION),
            ],
            'data' => ['language_record' => $row],
        ];
    }

    /** @return array<string, mixed> */
    private function exportTemplatePackage(string $code): array
    {
        $rows = $this->repository->findViewTemplatesByPackage($code);
        $first = $rows[0] ?? [];
        $pkgName = (string) ($first['package_code'] ?? ('template_' . $code));

        return [
            'manifest' => [
                'name' => $pkgName,
                'type' => 'template',
                'label' => (string) ($first['name'] ?? $pkgName),
                'theme_name' => $code,
                'version' => (string) ($first['version'] ?? self::DEFAULT_VERSION),
            ],
            'data' => ['view_templates' => $rows],
        ];
    }

    /** @return array<string, mixed> */
    private function exportModulePackage(string $name): array
    {
        $row = $this->repository->findModuleRecordByName($name);
        if ($row === null) {
            return ['manifest' => [], 'data' => []];
        }

        return [
            'manifest' => [
                'name' => (string) ($row['name'] ?? $name),
                'type' => (string) ($row['type'] ?? 'crud'),
                'label' => (string) ($row['label'] ?? $name),
                'version' => (string) ($row['version'] ?? self::DEFAULT_VERSION),
                'route_url' => (string) ($row['route_url'] ?? ''),
                'table_name' => $row['table_name'] ?? null,
            ],
            'data' => ['module_record' => $row],
        ];
    }

    /** @return array<string, mixed> */
    private function serializeManifestSummary(ExtensionManifestInterface $manifest): array
    {
        $summary = [
            'name' => $manifest->getName(),
            'label' => $manifest->getLabel(),
            'type' => $manifest->getType(),
            'version' => $manifest->getVersion(),
            'allowed_profiles' => $manifest->getAllowedProfiles(),
        ];

        if ($manifest instanceof LanguagePackageManifestInterface) {
            $summary['language_code'] = $manifest->getLanguageCode();
            $summary['locale'] = $manifest->getLocale();
            $summary['native_name'] = $manifest->getNativeName();
            $summary['direction'] = $manifest->getDirection();
            $summary['is_active'] = $manifest->isActive() ? 1 : 0;
        } elseif ($manifest instanceof TemplatePackageManifestInterface) {
            $summary['theme_name'] = $manifest->getThemeName();
            $summary['regions'] = $manifest->getRegions();
        }

        return $summary;
    }
}
