<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Relation\RelationOptionsQueryBuilder;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRelationQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRelationQueryRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Service for searching relation options and resolving entity display titles.
 *
 * Enforces fail-closed CBAC, Helpdesk company isolation, active lifecycle (`special_access = 1`),
 * bounded pagination (`[1, 100]`), escaped LIKE wildcards, and validated SQL identifiers.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RelationOptionsSearchService
{
    private const int MIN_LIMIT = 1;
    private const int MAX_LIMIT = 100;

    /** @var list<string> */
    private const array CANDIDATE_COLUMNS = [
        'name', 'title', 'subject', 'first_name', 'last_name',
        'product_name', 'service_name', 'digital_name', 'sold_item_name',
        'parent_id', 'job_title', 'email', 'tax_identifier', 'sku', 'identifier',
    ];

    /** @var list<string> */
    private const array SUBLABEL_KEYS = ['job_title', 'email', 'tax_identifier', 'sku', 'identifier'];

    /** @var list<string> */
    private const array FALLBACK_TITLE_KEYS = [
        'name', 'subject', 'title', 'contract_name',
        'product_name', 'service_name', 'digital_name', 'sold_item_name',
    ];

    private PDO $pdo;
    private EngineRelationQueryRepositoryInterface $repository;
    private RelationOptionsQueryBuilder $queryBuilder;

    public function __construct(
        PDO|EngineRelationQueryRepositoryInterface $pdo,
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityBuilder = null,
        ?EngineRelationQueryRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : new PDO('sqlite::memory:');
        $this->repository = $repository
            ?? ($pdo instanceof EngineRelationQueryRepositoryInterface
                ? $pdo
                : new SqlEngineRelationQueryRepository($this->pdo));
        $this->queryBuilder = new RelationOptionsQueryBuilder($this->pdo, $guard, $securityBuilder);
    }

    /**
     * Searches relation options for autocomplete and modal pickers with cycle exclusion.
     *
     * @param string                  $tableName   Target table name.
     * @param array<FieldMetadata>    $fields      Field metadata definitions.
     * @param string                  $query       Search filter string.
     * @param array<int>              $excludedIds Record IDs to exclude from results.
     * @param int                     $limit       Maximum rows to return (clamped to 1..100).
     * @param PermissionContext|null  $context     Active security context.
     * @param ModuleMetadata|null     $module      Target module metadata.
     * @return array<int, array<string, mixed>> List of matching records.
     */
    public function searchRelationOptions(
        string $tableName,
        array $fields,
        string $query,
        array $excludedIds,
        int $limit = 20,
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null,
    ): array {
        if (
            !$this->isSafeIdentifier($tableName)
            || !$this->canReadTargetModule($context, $module)
        ) {
            return [];
        }

        /** @var PermissionContext $context */
        /** @var ModuleMetadata $module */
        $safeLimit = max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit));
        $permittedFields = $this->filterPermittedFields($fields, $context, $module);
        $conditions = [];
        $params = [];

        $this->queryBuilder->appendSecurityAndLifecycleConditions(
            $tableName,
            $module,
            $fields,
            $context,
            $conditions,
            $params
        );
        $this->queryBuilder->appendExcludedIdsCondition($excludedIds, $conditions, $params);

        $searchCondition = $this->queryBuilder->buildSearchQueryConditions(
            $tableName,
            $query,
            $permittedFields,
            $params
        );
        if ($searchCondition !== null) {
            $conditions[] = $searchCondition;
        }

        $selectCols = $this->resolveFieldColumns($permittedFields, $tableName, 't', $context, $module);
        $whereClause = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $rows = $this->repository->fetchRelationOptionRows(
            $tableName,
            $selectCols,
            $whereClause,
            $params,
            $safeLimit
        );

        return $this->mapOptionItems($permittedFields, $rows);
    }

    /**
     * Resolves human-readable title for a row based on module field heuristics.
     *
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $row
     */
    public function resolveTitle(array $fields, array $row, int $id): string
    {
        $personTitle = $this->resolvePersonTitle($row);
        if ($personTitle !== null) {
            return $personTitle;
        }

        $fieldTitle = $this->resolveFieldTitle($fields, $row);
        if ($fieldTitle !== null) {
            return $fieldTitle;
        }

        return $this->resolveFallbackTitle($row, $id);
    }

    /**
     * Resolves explicit column projection list based on module fields.
     *
     * @param array<FieldMetadata> $fields    Module field definitions.
     * @param string               $tableName Target database table name.
     * @return string Escaped comma-separated column list.
     */
    public function resolveFieldColumns(
        array $fields,
        string $tableName,
        string $alias = '',
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null,
    ): string {
        $cols = ['id'];
        foreach ($fields as $field) {
            if ($this->isSafeIdentifier($field->fieldKey) && $this->hasColumn($tableName, $field->fieldKey)) {
                $cols[] = $field->fieldKey;
            }
        }

        foreach (self::CANDIDATE_COLUMNS as $candidate) {
            if ($this->isCandidateReadable($candidate, $context, $module) && $this->hasColumn($tableName, $candidate)) {
                $cols[] = $candidate;
            }
        }

        $prefix = $alias !== '' ? SqlIdentifierValidator::quote($alias) . '.' : '';
        $escaped = array_map(
            static fn(string $col): string => $prefix . SqlIdentifierValidator::quote($col),
            array_unique($cols)
        );

        return implode(', ', $escaped);
    }

    private function canReadTargetModule(?PermissionContext $context, ?ModuleMetadata $module): bool
    {
        if (
            $this->guard === null
            || $context === null
            || !$context->isAuthenticated()
            || $module === null
        ) {
            return false;
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        } catch (PermissionDeniedException) {
            return false;
        }

        return $this->guard->canReadModule($module, $context);
    }

    private function isCandidateReadable(
        string $candidate,
        ?PermissionContext $context,
        ?ModuleMetadata $module,
    ): bool {
        if ($candidate === 'parent_id' || $context === null || $module === null) {
            return true;
        }
        if ($this->guard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->guard->canField($context, $module->name, $candidate, 'read');
    }

    /**
     * @param array<FieldMetadata> $fields
     * @return array<FieldMetadata>
     */
    private function filterPermittedFields(
        array $fields,
        PermissionContext $context,
        ModuleMetadata $module,
    ): array {
        if ($this->guard === null) {
            return [];
        }

        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $module->name, $f->fieldKey, 'read')
        ));
    }

    /**
     * @param array<FieldMetadata>             $permittedFields
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function mapOptionItems(array $permittedFields, array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $title = $this->resolveTitle($permittedFields, $row, $id);
            $safeRow = $this->stripSensitiveRowFields($row);
            $items[] = [
                'id'       => $id,
                'label'    => $title,
                'sublabel' => $this->resolveSublabel($safeRow),
                'value'    => $id,
                'text'     => $title,
                'row'      => $safeRow,
            ];
        }

        return $items;
    }

    /**
     * Strips secret/credential columns from lookup option rows (`OWASP ASVS 5.0` V2/V3).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function stripSensitiveRowFields(array $row): array
    {
        $denylist = [
            'password_hash', 'legacy_password_hash', 'password', 'mfa_secret', 'mfa_backup_codes',
            'recovery_codes', 'totp_secret', 'two_factor_secret', 'api_key', 'api_key_hash', 'key_hash',
            'secret_key', 'private_key', 'client_secret', 'webhook_secret', 'smtp_password', 'imap_password',
            'token', 'remember_token', 'reset_token', 'password_reset_token', 'session_token',
            'access_token', 'refresh_token', 'unlock_token', 'auth_secret',
        ];
        foreach ($denylist as $key) {
            unset($row[$key]);
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function resolveSublabel(array $row): ?string
    {
        foreach (self::SUBLABEL_KEYS as $key) {
            if (!empty($row[$key])) {
                return (string) $row[$key];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function resolveFallbackTitle(array $row, int $id): string
    {
        foreach (self::FALLBACK_TITLE_KEYS as $key) {
            if (!empty($row[$key])) {
                return (string) $row[$key];
            }
        }

        return '#' . $id;
    }

    /** @param array<string, mixed> $row */
    private function resolvePersonTitle(array $row): ?string
    {
        if (!empty($row['first_name']) || !empty($row['last_name'])) {
            return trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        }

        return null;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $row
     */
    private function resolveFieldTitle(array $fields, array $row): ?string
    {
        foreach ($fields as $field) {
            if ($field->isTitleField() && !empty($row[$field->fieldKey])) {
                return (string) $row[$field->fieldKey];
            }
        }

        return null;
    }

    private function isSafeIdentifier(string $identifier): bool
    {
        return preg_match('/[\r\n]/', $identifier) !== 1 && SqlIdentifierValidator::isValid($identifier);
    }

    private function hasColumn(string $tableName, string $column): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $column);
    }
}
