<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Service\Support\PicklistBadgeMetadataResolver;
use App\Core\Engine\Domain\Repository\EngineMetadataAndDdlRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineMetadataAndDdlRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Compiles database metadata (modules, fields, sections, filters) into standalone
 * PHP cache files optimized for OPcache, achieving Zero-Query runtime reads (O(1)).
 */
final readonly class MetadataCompilerService
{
    private const string TABLE_FILTERS = 'core_filter_records';

    private string $tablePrefix;
    private MetadataCacheFileWriter $fileWriter;
    private EngineMetadataAndDdlRepositoryInterface $metadataDdlRepo;

    /** MetadataCompilerService constructor. */
    public function __construct(
        private PDO $pdo,
        private string $cacheDir,
        ?string $tablePrefix = null,
        ?MetadataCacheFileWriter $fileWriter = null,
        ?EngineMetadataAndDdlRepositoryInterface $metadataDdlRepo = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $prefixTier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($prefixTier === null || $prefixTier->prefix() !== $resolvedPrefix) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: t1_, t2_, t3_.', $resolvedPrefix)
            );
        }

        $this->tablePrefix = $prefixTier->prefix();
        $this->fileWriter = $fileWriter ?? new MetadataCacheFileWriter();
        $this->metadataDdlRepo = $metadataDdlRepo
            ?? new SqlEngineMetadataAndDdlRepository($this->pdo, $this->tablePrefix);
    }

    /**
     * Compiles metadata for the given canonical application tier profile.
     *
     * @throws InvalidArgumentException When profile is not one of panel, workspace, cms.
     */
    public function compile(string $profile, ?int $tierId = null): string
    {
        $tier = $this->resolveCanonicalTier($profile);
        $data = $this->fetchData($tier->value, $tierId);

        return $this->fileWriter->writeCompiledMetadata($this->cacheDir, $tier, $data);
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException When profile is not one of panel, workspace, cms.
     */
    public function fetchData(string $profile, ?int $tierId = null): array
    {
        $tier = $this->resolveCanonicalTier($profile);
        $resolvedTier = $tierId ?? $tier->tierId();
        $sqlFilterTier = ($resolvedTier === 1 && $tierId === null) ? null : $resolvedTier;
        $rawFiltersTable = $this->tablePrefix . self::TABLE_FILTERS;
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull(
            $this->pdo,
            $rawFiltersTable,
            SqlIdentifierValidator::quote($rawFiltersTable)
        );
        $raw = $this->metadataDdlRepo->fetchRawCompiledMetadataTables($sqlFilterTier, $coSelect);

        [$modulesByName, $modulesById] = $this->indexModules($tier, $raw['module_rows']);
        $allowedModuleIds = array_keys($modulesById);
        $picklistValues = $this->groupPicklistValues($raw['picklist_value_rows']);
        [$fieldsByModule, $globalSearchFields] = $this->partitionFields(
            $sqlFilterTier,
            $allowedModuleIds,
            $raw['field_rows']
        );

        return [
            'compiled_at'          => date('c'),
            'profile'              => $tier->value,
            'tier_id'              => $resolvedTier,
            'modules'              => $modulesByName,
            'modules_by_id'        => $modulesById,
            'sections'             => $this->groupByAllowedModule(
                $sqlFilterTier,
                $allowedModuleIds,
                $raw['section_rows'],
                'module_id'
            ),
            'fields'               => PicklistBadgeMetadataResolver::enrichCompiledModuleFields(
                $fieldsByModule,
                $picklistValues
            ),
            'global_search_fields' => PicklistBadgeMetadataResolver::enrichCompiledModuleFields(
                $globalSearchFields,
                $picklistValues
            ),
            'default_filters'      => $this->indexDefaultFilters(
                $sqlFilterTier,
                $allowedModuleIds,
                $raw['filter_rows']
            ),
            'picklist_values'      => $picklistValues,
            'uitypes'              => $raw['uitype_rows'],
            'relations_1m'         => $this->groupByAllowedModule(
                $sqlFilterTier,
                $allowedModuleIds,
                $raw['relation_1m_rows'],
                'source_module_id'
            ),
            'widgets'              => $raw['widget_rows'],
        ];
    }

    private function resolveCanonicalTier(string $profile): AppTier
    {
        $tier = AppTier::tryFrom($profile);
        if ($tier === null) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid metadata compilation profile "%s". Allowed profiles: panel, workspace, cms.',
                    $profile
                )
            );
        }

        return $tier;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{0: array<string, mixed>, 1: array<int, mixed>}
     */
    private function indexModules(AppTier $activeTier, array $rows): array
    {
        $modulesByName = [];
        $modulesById = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $id = (int) $row['id'];
            if ($this->shouldIndexByName($modulesByName[$name] ?? null, $row, $activeTier)) {
                $modulesByName[$name] = $row;
            }
            $sysKey = trim((string) ($row['system_key'] ?? ''));
            if ($sysKey !== '') {
                $modulesByName[$sysKey] = $row;
            }
            $rowTier = trim((string) ($row['tier'] ?? ''));
            if ($rowTier !== '') {
                $modulesByName[$rowTier . '.' . $name] = $row;
            }
            $modulesById[$id] = $row;
        }

        return [$modulesByName, $modulesById];
    }

    /** @param array<int> $allowedModuleIds */
    private function isAllowedModule(?int $resolvedTier, array $allowedModuleIds, int $moduleId): bool
    {
        return $resolvedTier === null || $allowedModuleIds === [] || in_array($moduleId, $allowedModuleIds, true);
    }

    /**
     * @param array<int>                 $allowedModuleIds
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function groupByAllowedModule(
        ?int $resolvedTier,
        array $allowedModuleIds,
        array $rows,
        string $keyCol,
    ): array {
        $grouped = [];
        foreach ($rows as $row) {
            $mId = (int) ($row[$keyCol] ?? 0);
            if ($this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                $grouped[$mId][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param array<int>                 $allowedModuleIds
     * @param list<array<string, mixed>> $fieldRows
     * @return array{0: array<int, list<array<string, mixed>>>, 1: array<int, list<array<string, mixed>>>}
     */
    private function partitionFields(?int $resolvedTier, array $allowedModuleIds, array $fieldRows): array
    {
        $fields = [];
        $globalSearch = [];
        foreach ($fieldRows as $fRow) {
            $mId = (int) $fRow['module_id'];
            if (!$this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                continue;
            }
            $fields[$mId][] = $fRow;
            if (!empty($fRow['is_global_search'])) {
                $globalSearch[$mId][] = $fRow;
            }
        }

        return [$fields, $globalSearch];
    }

    /**
     * @param array<int>                 $allowedModuleIds
     * @param list<array<string, mixed>> $filterRows
     * @return array<int, array<string, mixed>>
     */
    private function indexDefaultFilters(?int $resolvedTier, array $allowedModuleIds, array $filterRows): array
    {
        $defaultFilters = [];
        foreach ($filterRows as $fltRow) {
            $mId = (int) $fltRow['module_id'];
            if ($this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                $defaultFilters[$mId] = $fltRow;
            }
        }

        return $defaultFilters;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function groupPicklistValues(array $rows): array
    {
        $picklistValues = [];
        foreach ($rows as $pvRow) {
            $picklistValues[(int) $pvRow['picklist_id']][] = $pvRow;
        }

        return $picklistValues;
    }

    /**
     * @param array<string, mixed>|null $current
     * @param array<string, mixed>      $candidate
     */
    private function shouldIndexByName(?array $current, array $candidate, AppTier $activeTier): bool
    {
        if ($current === null) {
            return true;
        }
        $currTier = AppTier::tryFromProfile((string) ($current['tier'] ?? ''));
        $candTier = AppTier::tryFromProfile((string) ($candidate['tier'] ?? ''));
        if ($candTier === $activeTier) {
            return true;
        }

        return $currTier !== $activeTier;
    }
}
