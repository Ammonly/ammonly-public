<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\DuplicatePreviewRequestDto;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Zero-hardcoding Duplicate Candidate Detector for single-record cards:
 * introspects `is_unique = 1` and identifier/email columns on any module table,
 * returning BOLA- and field-read-authorized sibling records strictly within the actor's tier.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordDuplicateDetectorService
{
    private const array CANDIDATE_KEYS = [
        'tax_identifier',
        'vat_number',
        'nip',
        'regon',
        'krs',
        'email',
        'company_email',
    ];

    private string $defaultPrefix;
    private ?PermissionGuard $guard;
    private SqlRecordDuplicateRepository $repo;

    public function __construct(
        private ?PDO $pdo = null,
        ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
        ?SqlRecordDuplicateRepository $repo = null,
    ) {
        $this->guard = $guard;
        $this->defaultPrefix = $this->resolveDefaultPrefix($defaultPrefix);
        $this->repo = $repo ?? new SqlRecordDuplicateRepository($pdo, $this->defaultPrefix);
    }

    /**
     * @param array<string, mixed>|null $record
     * @return list<array<string, mixed>>
     * @throws PermissionDeniedException When guard is absent, tier crosses boundary, or actor lacks record access.
     */
    public function detectDuplicates(
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        ?array $record = null,
        ?string $tablePrefix = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $mod === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return [];
        }
        if ($this->guard === null) {
            throw PermissionDeniedException::superuserRequired($mod);
        }

        $prefix = $this->assertAndResolvePrefix($mod, $tablePrefix, $context);
        $this->assertHelpdeskCompanyBound($mod, $recordId, $context);

        $modRow = $this->repo->resolveModuleRow($prefix, $mod);
        $table = (string) ($modRow['table_name'] ?? '');
        $cols = ($table !== '' && SqlIdentifierValidator::isValid($table))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $activeRow = $this->loadAuthorizedTargetCandidate($table, $cols, $mod, $recordId, $context, $record);
        if ($activeRow === null || (int) ($activeRow['special_access'] ?? 0) !== 1) {
            return [];
        }
        if (!$this->guard->canRecord($context, $activeRow + ['module_name' => $mod], 'read')) {
            throw PermissionDeniedException::ownerRequired($mod, $recordId);
        }

        $matchFields = $this->resolveReadableIdentifierValues(
            $prefix,
            (int) ($modRow['id'] ?? 0),
            $mod,
            $cols,
            $activeRow,
            $context
        );

        return $matchFields === []
            ? []
            : $this->mergeFingerprintAndColumnDuplicates(
                $prefix,
                $mod,
                $this->formatAuthorizedDuplicates($mod, $table, $cols, $recordId, $matchFields, $context),
                $recordId,
                $matchFields,
                $activeRow,
                $context
            );
    }

    /**
     * @param array<string, mixed>      $cols
     * @param array<string, mixed>|null $record
     * @return array<string, mixed>|null
     */
    private function loadAuthorizedTargetCandidate(
        string $table,
        array $cols,
        string $mod,
        int $recordId,
        PermissionContext $context,
        ?array $record,
    ): ?array {
        if ($table === '' || $this->pdo === null || !($this->guard?->canView($context, 'module', $mod) ?? false)) {
            return null;
        }
        if ($record !== null) {
            return $record;
        }

        return $cols !== []
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId, array_keys($cols))
            : null;
    }

    /**
     * @param list<array<string, mixed>> $baseDuplicates
     * @param array<string, string>      $matchFields
     * @param array<string, mixed>       $activeRow
     * @return list<array<string, mixed>>
     */
    private function mergeFingerprintAndColumnDuplicates(
        string $prefix,
        string $mod,
        array $baseDuplicates,
        int $recordId,
        array $matchFields,
        array $activeRow,
        PermissionContext $context,
    ): array {
        $byId = [];
        foreach ($baseDuplicates as $item) {
            $byId[(int) $item['id']] = $item;
        }
        $live = new LiveDuplicateCheckService($this->pdo, $this->guard, $prefix);
        foreach ($matchFields as $fieldKey => $val) {
            if (!($this->guard?->canField($context, $mod, $fieldKey, 'write') ?? false)) {
                continue;
            }
            $preview = $live->previewFieldDuplicates(
                $mod,
                new DuplicatePreviewRequestDto($fieldKey, $val, $recordId, $activeRow),
                $context,
                $prefix
            );
            foreach ($preview['matches'] as $card) {
                $cid = isset($card['id']) ? (int) $card['id'] : 0;
                if ($cid > 0 && !isset($byId[$cid])) {
                    $byId[$cid] = [
                        'id'            => $cid,
                        'title'         => (string) ($card['title'] ?? "#{$cid}"),
                        'matched_field' => (string) ($card['matched_field'] ?? $fieldKey),
                    ];
                }
            }
        }

        return array_values($byId);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $record
     * @return array<string, string>
     */
    private function resolveReadableIdentifierValues(
        string $prefix,
        int $moduleId,
        string $mod,
        array $cols,
        array $record,
        PermissionContext $context,
    ): array {
        $baseKeys = $this->repo->fetchConfiguredDuplicateKeys($prefix) ?? self::CANDIDATE_KEYS;
        $keys = array_merge($baseKeys, $this->repo->fetchUniqueFieldKeys($prefix, $moduleId));
        $matched = [];
        foreach (array_unique($keys) as $col) {
            if (
                !isset($cols[$col])
                || !SqlIdentifierValidator::isValid($col)
                || !$this->guard?->canField($context, $mod, $col, 'read')
            ) {
                continue;
            }
            $val = trim((string) ($record[$col] ?? ''));
            if ($val !== '') {
                $matched[$col] = $val;
            }
        }

        return $matched;
    }

    /**
     * @param array<string, mixed>  $cols
     * @param array<string, string> $matchFields
     * @return list<array<string, mixed>>
     */
    private function formatAuthorizedDuplicates(
        string $mod,
        string $table,
        array $cols,
        int $recordId,
        array $matchFields,
        PermissionContext $context,
    ): array {
        $titleCol = $this->resolveDisplayColumn($cols);
        $canReadTitle = $titleCol !== null && ($this->guard?->canField($context, $mod, $titleCol, 'read') ?? false);
        $queryTitleCol = $canReadTitle ? $titleCol : null;
        $rows = $this->repo->queryMatchingSiblingRows($table, $cols, $recordId, $matchFields, $queryTitleCol);
        $duplicates = [];

        foreach ($rows as $r) {
            if (
                (int) ($r['special_access'] ?? 1) !== 1
                || !($this->guard?->canRecord($context, $r + ['module_name' => $mod], 'read') ?? false)
            ) {
                continue;
            }
            $id = (int) ($r['id'] ?? 0);
            $matchedField = $this->identifyFirstReadableMatchedField($mod, $r, $matchFields, $context);
            if ($matchedField === null) {
                continue;
            }
            $duplicates[] = [
                'id'            => $id,
                'title'         => ($queryTitleCol !== null && !empty($r[$queryTitleCol]))
                    ? (string) $r[$queryTitleCol]
                    : "#{$id}",
                'matched_field' => $matchedField,
            ];
        }

        return $duplicates;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $matchFields
     */
    private function identifyFirstReadableMatchedField(
        string $mod,
        array $row,
        array $matchFields,
        PermissionContext $context,
    ): ?string {
        foreach ($matchFields as $col => $val) {
            if (
                ($this->guard?->canField($context, $mod, $col, 'read') ?? false)
                && strtolower(trim((string) ($row[$col] ?? ''))) === strtolower($val)
            ) {
                return $col;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $cols */
    private function resolveDisplayColumn(array $cols): ?string
    {
        foreach (['name', 'company_name', 'title', 'subject', 'email'] as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    private function assertAndResolvePrefix(
        string $mod,
        ?string $tablePrefix,
        PermissionContext $context,
    ): string {
        CrossTierBoundaryGuard::assertModuleTierBoundary($mod, $context);

        $requestedLevel = null;
        if ($tablePrefix !== null && trim($tablePrefix) !== '') {
            $candidate = trim($tablePrefix);
            if (!TierRegistry::isValidPrefix((string) ($candidate))) {
                throw new PermissionDeniedException(sprintf('Invalid tier table prefix "%s".', $candidate));
            }
            $tier = AppTier::tryFromPrefix($candidate)
                ?? throw new PermissionDeniedException(sprintf('Unknown tier table prefix "%s".', $candidate));
            $requestedLevel = $tier->value;
        }

        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($requestedLevel, $context);
        if ($safeLevel !== null) {
            $resolvedTier = AppTier::tryFromProfile($safeLevel)
                ?? throw new PermissionDeniedException('Resolved tier level is invalid.');

            return $resolvedTier->prefix();
        }

        return $this->defaultPrefix;
    }

    private function assertHelpdeskCompanyBound(string $mod, int $recordId, PermissionContext $context): void
    {
        if (
            \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !($this->guard?->canView($context, 'all_companies', $mod) ?? false)
            && ($context->actorCompanyId === null || $context->actorCompanyId <= 0)
        ) {
            throw PermissionDeniedException::ownerRequired($mod, $recordId);
        }
    }

    private function resolveDefaultPrefix(?string $defaultPrefix): string
    {
        if ($defaultPrefix !== null && trim($defaultPrefix) !== '') {
            $candidate = trim($defaultPrefix);
            if (!TierRegistry::isValidPrefix((string) ($candidate))) {
                throw new InvalidArgumentException(sprintf('Invalid default table prefix "%s".', $candidate));
            }

            return $candidate;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
