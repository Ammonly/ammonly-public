<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\Catalog\TemplateVariableCatalogResolver;
use App\Core\Template\Application\Service\Enricher\TemplateCounterpartyEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateInventoryEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateStructureIssuerEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateTicketSlaEnricher;
use App\Core\Template\Application\Service\Locale\TemplateRecipientLocaleDetector;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Metadata-Driven Context and Variable Resolver for Templates with CBAC, active-tier isolation,
 * `special_access = 1` lifecycle filtering, Helpdesk `company_id` isolation, and secret stripping.
 */
final class TemplateVariableResolver implements TemplateVariableResolverInterface
{
    private const string DEFAULT_APP_NAME = 'Ammonly';
    private const string DEFAULT_LOCALE = 'pl';

    private readonly TemplateInventoryEnricher $inventoryEnricher;
    private readonly TemplateCounterpartyEnricher $counterpartyEnricher;
    private readonly TemplateStructureIssuerEnricher $issuerEnricher;
    private readonly TemplateTicketSlaEnricher $ticketSlaEnricher;
    private string $tablePrefix;
    /** @var array<string, ?string> */
    private array $moduleTableCache = [];
    /** @var array<string, list<string>> */
    private array $tableColumnsCache = [];

    public function __construct(
        private ?PDO $pdo = null,
        ?TemplateInventoryEnricher $inventoryEnricher = null,
        ?TemplateCounterpartyEnricher $counterpartyEnricher = null,
        ?TemplateStructureIssuerEnricher $issuerEnricher = null,
        ?string $tablePrefix = null,
        ?TemplateTicketSlaEnricher $ticketSlaEnricher = null,
        private readonly ?PermissionContext $defaultContext = null,
        private readonly ?PermissionGuard $defaultGuard = null,
        private readonly bool $allowSystemContext = true,
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix);
        $this->inventoryEnricher = $inventoryEnricher ?? new TemplateInventoryEnricher($this->pdo);
        $this->counterpartyEnricher = $counterpartyEnricher
            ?? new TemplateCounterpartyEnricher($this->pdo, $this->tablePrefix);
        $this->issuerEnricher = $issuerEnricher ?? new TemplateStructureIssuerEnricher($this->pdo, $this->tablePrefix);
        $this->ticketSlaEnricher = $ticketSlaEnricher ?? new TemplateTicketSlaEnricher($this->pdo, $this->tablePrefix);
    }

    public static function isSensitiveColumn(string $column): bool
    {
        return TemplateRowSecurityFilter::isSensitiveColumn($column);
    }

    /** {@inheritdoc} */
    public function resolveContext(
        string $moduleName, ?int $recordId = null, array $overrides = [], ?array $user = null,
        ?PermissionContext $context = null, ?PermissionGuard $permissionGuard = null
    ): array {
        $activeContext = $context ?? $this->defaultContext;
        $activeGuard = $permissionGuard ?? $this->defaultGuard;
        $recordData = $this->loadRecordData($moduleName, $recordId, $activeContext, $activeGuard);
        if ($recordId === null || $recordData !== []) {
            $recordData = array_merge($recordData, $overrides);
            $recordData = $this->ticketSlaEnricher->enrich($moduleName, $recordId, $recordData);
        }
        $issuer = $this->issuerEnricher->resolveIssuer();

        return [
            'record'   => $recordData, 'sla' => $recordData['sla'] ?? [],
            'contract' => $recordData['contract'] ?? [], 'csat' => $recordData['csat'] ?? [],
            'issuer'   => $issuer, 'company' => $issuer,
            'user'     => $this->buildUserContext($user), 'system' => $this->mergeIssuerSystemContext($issuer),
            'context'  => [
                'today' => date('Y-m-d'), 'now' => date('Y-m-d H:i:s'), 'date' => date('Y-m-d'),
                'module' => $moduleName, 'record_id' => $recordId,
                'locale' => TemplateRecipientLocaleDetector::detect($recordData),
            ],
        ];
    }

    /** {@inheritdoc} */
    public function resolveListContext(
        string $moduleName, array $recordIds = [], ?array $user = null,
        ?PermissionContext $context = null, ?PermissionGuard $permissionGuard = null
    ): array {
        $activeContext = $context ?? $this->defaultContext;
        $activeGuard = $permissionGuard ?? $this->defaultGuard;
        $records = $this->loadRecordsList($moduleName, $recordIds, $activeContext, $activeGuard);
        $issuer = $this->issuerEnricher->resolveIssuer();

        return [
            'records' => $records, 'total_count' => count($records),
            'issuer' => $issuer, 'company' => $issuer,
            'user' => $this->buildUserContext($user), 'system' => $this->mergeIssuerSystemContext($issuer),
            'context' => [
                'today' => date('Y-m-d'), 'now' => date('Y-m-d H:i:s'), 'date' => date('Y-m-d'),
                'module' => $moduleName, 'locale' => self::DEFAULT_LOCALE,
            ],
        ];
    }

    /** {@inheritdoc} */
    public function getAvailableVariables(
        string $moduleName, ?PermissionContext $context = null, ?PermissionGuard $permissionGuard = null
    ): array {
        $activeContext = $context ?? $this->defaultContext;
        $activeGuard = $permissionGuard ?? $this->defaultGuard;
        if ($activeContext !== null && (!$activeContext->isAuthenticated() || $activeGuard === null)) {
            return (new TemplateVariableCatalogResolver())->resolveCatalog($moduleName, []);
        }

        $fields = array_values(array_filter(
            $this->fetchModuleFields($moduleName),
            static function (array $f) use ($moduleName, $activeContext, $activeGuard): bool {
                $key = (string) ($f['field_key'] ?? '');
                $safe = $key !== '' && !TemplateRowSecurityFilter::isSensitiveColumn($key);

                return $safe
                    && ($activeContext === null || $activeGuard->canField($activeContext, $moduleName, $key, 'read'));
            }
        ));

        return (new TemplateVariableCatalogResolver())->resolveCatalog($moduleName, $fields);
    }

    /** @return array{0: string, 1: list<string>}|null */
    private function getModuleTableAndColumns(string $moduleName): ?array
    {
        $table = $this->pdo !== null ? $this->getModuleTableName($moduleName) : null;
        $columns = $table !== null ? $this->introspectTableColumns($table) : [];

        return ($table !== null && $columns !== []) ? [$table, $columns] : null;
    }

    /** @return list<string> */
    private function introspectTableColumns(string $table): array
    {
        if (isset($this->tableColumnsCache[$table])) {
            return $this->tableColumnsCache[$table];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        try {
            if ((string) $this->pdo?->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $this->pdo !== null) {
                $colsStmt = $this->pdo->query("PRAGMA table_info({$quotedTable})");
                if ($colsStmt !== false) {
                    $cols = array_map(
                        static fn(array $r): string => (string) ($r['name'] ?? ''),
                        $colsStmt->fetchAll(PDO::FETCH_ASSOC)
                    );
                    return $this->tableColumnsCache[$table] = array_values(
                        array_filter($cols, static fn(string $c): bool => $c !== '')
                    );
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        $colsStmt = $this->pdo?->prepare("SHOW COLUMNS FROM {$quotedTable}");
        $colsStmt?->execute();
        $columns = $colsStmt?->fetchAll(PDO::FETCH_COLUMN);

        return $this->tableColumnsCache[$table] = is_array($columns)
            ? array_values(array_filter($columns, is_string(...)))
            : [];
    }

    /**
     * Authorizes actor access; a `null` context is permitted strictly for non-HTTP system/workflow callers
     * (e.g. `WorkflowEmailActionHandler`) unless `$allowSystemContext` is explicitly disabled.
     */
    private function isActorAuthorized(?PermissionContext $context, ?PermissionGuard $guard, string $module): bool
    {
        if ($context === null) {
            return $this->allowSystemContext;
        }

        return $context->isAuthenticated() && $guard !== null && $guard->canView($context, $module, $module);
    }

    /** @return array<string, mixed> */
    private function loadRecordData(
        string $moduleName, ?int $recordId, ?PermissionContext $context, ?PermissionGuard $guard
    ): array {
        $allowed = $this->isActorAuthorized($context, $guard, $moduleName);
        $info = ($allowed && $recordId !== null && $recordId > 0)
            ? $this->getModuleTableAndColumns($moduleName) : null;
        if ($info === null || $recordId === null) {
            return [];
        }
        [$table, $columns] = $info;
        $row = $this->fetchRawRecordRow($table, $moduleName, $columns, $recordId, $context, $guard);
        if ($row === null || !TemplateRowSecurityFilter::isRowAccessible($row, $moduleName, $context, $guard)) {
            return [];
        }
        $filtered = TemplateRowSecurityFilter::filterRowFields($row, $moduleName, $context, $guard);
        $enriched = $this->inventoryEnricher->enrich($table, $recordId, $filtered, $moduleName, $context, $guard);

        return $this->counterpartyEnricher->enrich($enriched, $context, $guard);
    }

    /** @param list<string> $columns @return array<string, mixed>|null */
    private function fetchRawRecordRow(
        string $table, string $moduleName, array $columns, int $recordId,
        ?PermissionContext $context, ?PermissionGuard $guard
    ): ?array {
        $selectable = TemplateRowSecurityFilter::filterNonSensitiveColumnNames($columns);
        if ($selectable === [] || $this->pdo === null) {
            return null;
        }
        $escapedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectable));
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = '`id` = :id' . (in_array('special_access', $columns, true) ? ' AND `special_access` = 1' : '');
        $params = [':id' => $recordId];
        $this->appendSecurityPredicates($whereSql, $params, $table, $moduleName, $columns, $context, $guard);

        $stmt = $this->pdo->prepare("SELECT {$escapedCols} FROM {$quotedTable} WHERE {$whereSql} LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<int> $recordIds @return array<int, array<string, mixed>> */
    private function loadRecordsList(
        string $moduleName, array $recordIds = [], ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $info = $this->isActorAuthorized($context, $guard, $moduleName)
            ? $this->getModuleTableAndColumns($moduleName) : null;
        if ($info === null || $this->pdo === null) {
            return [];
        }
        [$table, $columns] = $info;
        $selectable = TemplateRowSecurityFilter::filterNonSensitiveColumnNames($columns);
        $rawRows = $selectable !== []
            ? $this->executeListQuery($table, $moduleName, $columns, $selectable, $recordIds, $context, $guard) : [];
        $authorized = [];
        foreach ($rawRows as $row) {
            if (is_array($row) && TemplateRowSecurityFilter::isRowAccessible($row, $moduleName, $context, $guard)) {
                $authorized[] = TemplateRowSecurityFilter::filterRowFields($row, $moduleName, $context, $guard);
            }
        }

        return $authorized;
    }

    /**
     * @param list<string> $allColumns @param list<string> $selectable @param array<int> $recordIds
     * @return array<int, mixed>
     */
    private function executeListQuery(
        string $table, string $moduleName, array $allColumns, array $selectable,
        array $recordIds, ?PermissionContext $context, ?PermissionGuard $guard
    ): array {
        $escapedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectable));
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = '1=1' . (in_array('special_access', $allColumns, true) ? ' AND `special_access` = 1' : '');
        if ($recordIds !== []) {
            $safeIds = array_values(array_filter(array_map('intval', $recordIds), static fn(int $id): bool => $id > 0));
            if ($safeIds === []) {
                return [];
            }
            $whereSql .= ' AND `id` IN (' . implode(',', $safeIds) . ')';
        }
        $params = [];
        $this->appendSecurityPredicates($whereSql, $params, $table, $moduleName, $allColumns, $context, $guard);

        return $this->runPreparedOrDirectListQuery(
            "SELECT {$escapedCols} FROM {$quotedTable} WHERE {$whereSql} ORDER BY `id` DESC LIMIT 500",
            $params
        );
    }

    /** @param array<string, mixed> $params @param list<string> $columns */
    private function appendSecurityPredicates(
        string &$whereSql, array &$params, string $table, string $moduleName,
        array $columns, ?PermissionContext $context, ?PermissionGuard $guard
    ): void {
        if ($context === null) {
            return;
        }
        $hasCompanyScope = $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && in_array('company_id', $columns, true);
        if ($hasCompanyScope) {
            $whereSql .= ' AND `company_id` = :actor_company_id';
            $params[':actor_company_id'] = $context->actorCompanyId;
        }
        if (
            in_array('owner', $columns, true)
            && TemplateRowSecurityFilter::shouldScopeByOwner($table, $moduleName, $context, $guard)
        ) {
            $whereSql .= ' AND `owner` = :owner_uid';
            $params[':owner_uid'] = $context->actorUserId;
        }
    }

    /** @param array<string, mixed> $params @return array<int, mixed> */
    private function runPreparedOrDirectListQuery(string $sql, array $params): array
    {
        if ($params !== []) {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute($params);
            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }
        $stmt = $this->pdo?->query($sql);
        return ($stmt !== null && $stmt !== false) ? (array) $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    private function getModuleTableName(string $moduleName): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        if (array_key_exists($moduleName, $this->moduleTableCache)) {
            return $this->moduleTableCache[$moduleName];
        }
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $res = $stmt->fetchColumn();
        return $this->moduleTableCache[$moduleName] = is_string($res) && $res !== '' ? $res : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchModuleFields(string $moduleName): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $f = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $m = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $u = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        $sql = "SELECT f.`field_key`, f.`label`, u.`category` FROM {$f} f JOIN {$m} m ON m.`id` = f.`module_id` "
            . "LEFT JOIN {$u} u ON u.`id` = f.`uitype_id` "
            . "WHERE m.`name` = :module_name AND m.`is_active` = 1 AND f.`special_access` = 1 ORDER BY f.`sort_order`";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_name' => $moduleName]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $issuer @return array<string, string> */
    private function mergeIssuerSystemContext(array $issuer): array
    {
        return [
            'app_name' => self::DEFAULT_APP_NAME, 'company_name' => (string) ($issuer['name'] ?? ''),
            'company_nip' => (string) ($issuer['tax_identifier'] ?? ''),
            'company_address' => (string) ($issuer['address'] ?? ''),
            'bank_account' => (string) ($issuer['bank_account'] ?? ''),
            'app_url' => AppUrlResolver::resolveBaseUrl(null, false),
            'support_email' => (string) ($issuer['email'] ?? ''),
        ];
    }

    /** @param array<string, mixed>|null $user @return array<string, mixed> */
    private function buildUserContext(?array $user): array
    {
        return [
            'id' => (int) ($user['id'] ?? 1), 'email' => (string) ($user['email'] ?? ''),
            'full_name' => (string) ($user['full_name'] ?? ($user['username'] ?? 'Administrator')),
            'phone' => (string) ($user['phone'] ?? ''), 'job_title' => (string) ($user['job_title'] ?? 'Administrator'),
            'signature_html' => (string) ($user['signature_html'] ?? ''),
        ];
    }
}
