<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Repository\EngineCalendarQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Repository\SqlEngineCalendarQueryRepository;
use PDO;

/**
 * Resolves and authorizes temporal start/end and title columns for scoped calendar projections.
 */
final readonly class ScopedCalendarProjectionResolver
{
    private const array TEMPORAL_UITYPE_IDS = [
        UiTypeId::DatePicker->value,
        UiTypeId::DateTimePicker->value,
        UiTypeId::SlaCountdownBadge->value,
    ];
    private const array TEMPORAL_SQL_TYPES = ['date', 'datetime', 'timestamp'];

    private EngineCalendarQueryRepositoryInterface $repository;

    public function __construct(
        PDO|EngineCalendarQueryRepositoryInterface $pdo,
        private PermissionGuard $guard,
    ) {
        $this->repository = $pdo instanceof EngineCalendarQueryRepositoryInterface
            ? $pdo
            : new SqlEngineCalendarQueryRepository($pdo);
    }

    /**
     * Resolves authorized temporal projection columns (`start`, `end`, `title`).
     *
     * Explicit caller overrides (`dateStartField` / `dateEndField`) MUST be declared temporal columns
     * passing `PermissionGuard::canField(..., 'read')`; any invalid override fails closed.
     *
     * @param array<string, array{name: string, type: string, is_nullable: bool, default: mixed}> $cols
     * @param array<string, mixed>                                                                $modMeta
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    public function resolve(
        array $cols,
        EngineViewScopeDto $scope,
        array $modMeta,
        string $activePrefix,
        PermissionContext $context,
    ): array {
        $bootCfg = BootstrapModuleCatalogConfig::load();
        $proj = is_array($bootCfg['calendar_projection'] ?? null) ? $bootCfg['calendar_projection'] : [];
        $calCfg = is_array($modMeta['calendar_config'] ?? null) ? $modMeta['calendar_config'] : [];
        $cfgStart = $this->firstNonEmptyString($calCfg['start_col'] ?? null, $calCfg['start_field'] ?? null);
        $cfgEnd = $this->firstNonEmptyString($calCfg['end_col'] ?? null, $calCfg['end_field'] ?? null);
        $cfgTitle = $this->firstNonEmptyString($calCfg['title_col'] ?? null, $calCfg['title_field'] ?? null);
        $metaTitle = is_string($modMeta['title_field'] ?? null) ? $modMeta['title_field'] : null;

        $allowedDateCols = $this->resolveAllowedTemporalColumns(
            $cols,
            (int) ($modMeta['id'] ?? 0),
            $activePrefix,
            $cfgStart,
            $cfgEnd,
            $proj
        );
        $startCol = $this->resolveTemporalField(
            $scope->dateStartField,
            array_merge([$cfgStart], $this->toStrings($proj['start_candidates'] ?? [])),
            $allowedDateCols,
            $scope->targetModule,
            $context
        );
        if ($startCol === null) {
            return [null, null, null];
        }

        if ($scope->dateEndField !== null && $scope->dateEndField !== '') {
            $endCol = $this->resolveTemporalField(
                $scope->dateEndField,
                [],
                $allowedDateCols,
                $scope->targetModule,
                $context
            );
            if ($endCol === null) {
                return [null, null, null];
            }
        } else {
            $endCol = $this->resolveTemporalField(
                null,
                array_merge([$cfgEnd], $this->toStrings($proj['end_candidates'] ?? [])),
                $allowedDateCols,
                $scope->targetModule,
                $context
            );
        }

        $titleCol = $this->firstExistingColumn($cols, array_merge(
            [$cfgTitle, $metaTitle],
            $this->toStrings($proj['title_candidates'] ?? [])
        ));

        return [$startCol, $endCol, $titleCol];
    }

    /**
     * @param array<string, array{name: string, type: string, is_nullable: bool, default: mixed}> $cols
     * @param array<string, mixed>                                                                $proj
     * @return array<string, true>
     */
    private function resolveAllowedTemporalColumns(
        array $cols,
        int $moduleId,
        string $activePrefix,
        ?string $cfgStart,
        ?string $cfgEnd,
        array $proj,
    ): array {
        $declared = $this->repository->findDeclaredTemporalFieldKeys(
            $activePrefix,
            $moduleId,
            self::TEMPORAL_UITYPE_IDS
        );
        $allowed = $this->collectTemporalSchemaColumns($cols);
        $candidates = $declared ?? array_merge(
            [$cfgStart, $cfgEnd],
            $this->toStrings($proj['start_candidates'] ?? []),
            $this->toStrings($proj['end_candidates'] ?? [])
        );
        foreach ($candidates as $cand) {
            if (is_string($cand) && $cand !== '' && isset($cols[$cand])) {
                $allowed[$cand] = true;
            }
        }

        return $allowed;
    }

    /**
     * @param array<string, array{name: string, type: string, is_nullable: bool, default: mixed}> $cols
     * @return array<string, true>
     */
    private function collectTemporalSchemaColumns(array $cols): array
    {
        $allowed = [];
        foreach ($cols as $colName => $colMeta) {
            $sqlType = strtolower(trim((string) preg_replace('/\(.*/', '', (string) ($colMeta['type'] ?? ''))));
            if (in_array($sqlType, self::TEMPORAL_SQL_TYPES, true)) {
                $allowed[$colName] = true;
            }
        }

        return $allowed;
    }

    /**
     * @param list<string|null>   $fallbacks
     * @param array<string, true> $allowedDateCols
     */
    private function resolveTemporalField(
        ?string $requested,
        array $fallbacks,
        array $allowedDateCols,
        string $moduleName,
        PermissionContext $context,
    ): ?string {
        if ($requested !== null && $requested !== '') {
            return (
                isset($allowedDateCols[$requested])
                && $this->guard->canField($context, $moduleName, $requested, 'read')
            ) ? $requested : null;
        }
        foreach ($fallbacks as $cand) {
            if (
                is_string($cand)
                && $cand !== ''
                && isset($allowedDateCols[$cand])
                && $this->guard->canField($context, $moduleName, $cand, 'read')
            ) {
                return $cand;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $cols @param list<string|null> $candidates */
    private function firstExistingColumn(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $cand) {
            if (is_string($cand) && $cand !== '' && isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    private function firstNonEmptyString(mixed $first, mixed $second): ?string
    {
        if (is_string($first) && $first !== '') {
            return $first;
        }

        return is_string($second) && $second !== '' ? $second : null;
    }

    /** @return list<string> */
    private function toStrings(mixed $raw): array
    {
        return is_array($raw)
            ? array_values(array_filter($raw, static fn(mixed $v): bool => is_string($v) && $v !== ''))
            : [];
    }
}
