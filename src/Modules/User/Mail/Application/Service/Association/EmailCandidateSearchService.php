<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Infrastructure\Repository\SqlEmailOpportunityLinkRepository;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use Closure;
use PDO;

/** Searches CBAC/BOLA-authorized CRM candidate records for manual email association typeahead across tiers. */
final readonly class EmailCandidateSearchService
{
    private const string TR_CANDIDATE_PREFIX = 'webmail.candidate.';
    private const array TYPE_MODULE_MAP = [
        'contact' => 'contacts', 'company' => 'companies', 'partner' => 'partners', 'supplier' => 'suppliers',
        'project' => 'projects', 'contract' => 'contracts', 'opportunity' => 'opportunities', 'campaign' => 'campaigns',
        'task' => 'project_tasks', 'stage' => 'project_stages', 'ticket' => 'tickets',
        'quote' => 'quotes', 'order' => 'orders', 'invoice' => 'invoices',
    ];
    private const array EXTENDED_SEARCH_SPECS = [
        'supplier' => ['suppliers', ['name', 'supplier_name', 'email'], 'Supplier'],
        'campaign' => ['campaigns', ['name', 'campaign_no'], 'Campaign'],
        'stage'    => ['project_stages', ['stage_name'], 'Project stage'],
        'quote'    => ['quotes', ['quote_number', 'subject', 'name'], 'Quote'],
        'order'    => ['orders', ['order_number', 'subject', 'name'], 'Order'],
        'invoice'  => ['invoices', ['invoice_number', 'subject', 'name'], 'Invoice'],
    ];

    private string $tablePrefix;
    private PermissionGuard $permissionGuard;
    private SecurityFilterClauseBuilder $securityFilterBuilder;
    private SqlEmailOpportunityLinkRepository $opportunityRepo;

    public function __construct(
        private PDO $pdo, ?string $tablePrefix = null, ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null, private ?Closure $translator = null,
        ?SqlEmailOpportunityLinkRepository $opportunityRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $pfx = $this->tablePrefix;
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            new SqlAccessRepository($this->pdo, tablePrefix: $pfx),
            new SqlProfilePermissionRepository($this->pdo, tablePrefix: $pfx)
        );
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
        $this->opportunityRepo = $opportunityRepo ?? new SqlEmailOpportunityLinkRepository($this->pdo, $pfx);
    }

    public function search(string $type, string $query, int $limit = 8, ?PermissionContext $context = null): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 1 || $context === null || !$context->isAuthenticated()) {
            return [];
        }
        $safeLimit = max(1, min(50, $limit));
        if ($type === 'all') {
            return $this->searchAll($query, $safeLimit, $context);
        }
        $moduleName = self::TYPE_MODULE_MAP[$type] ?? null;

        return ($moduleName === null || !$this->isSearchAuthorized($moduleName, $context))
            ? []
            : $this->dispatchAuthorizedTypeSearch($type, $query, $safeLimit, $context);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function dispatchAuthorizedTypeSearch(
        string $type, string $query, int $safeLimit, PermissionContext $context,
    ): array {
        return isset(self::EXTENDED_SEARCH_SPECS[$type])
            ? $this->searchExtendedModule($type, $query, $safeLimit, $context)
            : $this->dispatchCoreTypeSearch($type, $query, $safeLimit, $context);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function dispatchCoreTypeSearch(
        string $type, string $query, int $safeLimit, PermissionContext $context,
    ): array {
        return match ($type) {
            'contact' => $this->searchContacts($query, $safeLimit, $context),
            'company' => $this->searchCompanies($query, $safeLimit, $context),
            'partner' => $this->searchPartners($query, $safeLimit, $context),
            'project' => $this->searchProjects($query, $safeLimit, $context),
            'contract' => $this->searchContracts($query, $safeLimit, $context),
            'opportunity' => $this->searchOpportunities($query, $safeLimit, $context),
            'task' => $this->searchTasks($query, $safeLimit, $context),
            'ticket' => $this->searchTickets($query, $safeLimit, $context),
            default => [],
        };
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function searchAll(string $query, int $limit, PermissionContext $context): array
    {
        $combined = [];
        $perTypeLimit = max(2, min(4, (int) ceil($limit / 3)));
        foreach (array_keys(self::TYPE_MODULE_MAP) as $entityType) {
            foreach ($this->search($entityType, $query, $perTypeLimit, $context) as $hit) {
                $combined[] = $hit;
                if (count($combined) >= $limit) {
                    return $combined;
                }
            }
        }

        return $combined;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchContacts(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('contacts', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_contacts_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term, ':q3' => $term];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('contacts', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`first_name`, `r`.`last_name`, `r`.`email` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}"
            . "(`r`.`first_name` LIKE :q1 OR `r`.`last_name` LIKE :q2 OR `r`.`email` LIKE :q3)"
            . "{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $firstName = (string) ($row['first_name'] ?? '');
            $lastName = (string) ($row['last_name'] ?? '');
            $email = (string) ($row['email'] ?? '');
            $name = trim($firstName . ' ' . $lastName);
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => $name !== '' ? $name : $email,
                'subtext' => $email, 'type' => 'contact',
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchCompanies(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('companies', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_companies_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term, ':q3' => $term];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('companies', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`name`, `r`.`tax_identifier`, `r`.`email`, `r`.`website` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}"
            . "(`r`.`name` LIKE :q1 OR `r`.`tax_identifier` LIKE :q2 OR `r`.`email` LIKE :q3)"
            . "{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $defaultLabel = $this->translate(self::TR_CANDIDATE_PREFIX . 'company', 'Company');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $sub = trim((string) ($row['tax_identifier'] ?? $row['website'] ?? $row['email'] ?? ''));
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row['name'] ?? ''),
                'subtext' => $sub !== '' ? $sub : $defaultLabel, 'type' => 'company',
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchPartners(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('partners', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_partners_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('partners', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`name`, `r`.`email`, `r`.`website` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}(`r`.`name` LIKE :q1 OR `r`.`email` LIKE :q2)"
            . "{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $defaultLabel = $this->translate(self::TR_CANDIDATE_PREFIX . 'partner', 'Partner');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $sub = trim((string) ($row['email'] ?? $row['website'] ?? ''));
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row['name'] ?? ''),
                'subtext' => $sub !== '' ? $sub : $defaultLabel, 'type' => 'partner',
            ];
        }
        return $results;
    }

    public function searchProjects(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchSingleColumnModule('projects', 'project_name', 'project', 'Project', $q, $l, $c);
    }

    public function searchContracts(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchSingleColumnModule('contracts', 'contract_name', 'contract', 'Contract', $q, $l, $c);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function searchSingleColumnModule(
        string $modName, string $col, string $type, string $fallbackLabel,
        string $query, int $limit, ?PermissionContext $context,
    ): array {
        if ($context === null || !$this->isSearchAuthorized($modName, $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_' . $modName . '_records';
        $params = [':q' => SqlParameterSanitizer::likeContains($query)];
        $secSql = $this->buildOwnerScopeClause($modName, $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`{$col}` FROM `{$table}` `r` "
            . 'WHERE ' . $this->buildActiveAccessPrefix($table) . "`r`.`{$col}` LIKE :q{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate(self::TR_CANDIDATE_PREFIX . $type, $fallbackLabel);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row[$col] ?? ''),
                'subtext' => $subtext, 'type' => $type,
            ];
        }
        return $results;
    }

    public function searchTasks(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchTwoColumnNumberedModule(
            ['mod' => 'project_tasks', 'no' => 'internal_number', 'title' => 'task_name'],
            ['type' => 'task', 'tr_key' => 'project_task', 'fallback' => 'Project task'], $q, $l, $c
        );
    }

    public function searchTickets(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchTwoColumnNumberedModule(
            ['mod' => 'tickets', 'no' => 'ticket_no', 'title' => 'subject'],
            ['type' => 'ticket', 'tr_key' => 'support_ticket', 'fallback' => 'Support ticket'], $q, $l, $c
        );
    }

    /**
     * @param array{mod: string, no: string, title: string} $colsSpec
     * @param array{type: string, tr_key: string, fallback: string} $labelSpec
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    private function searchTwoColumnNumberedModule(
        array $colsSpec, array $labelSpec, string $query, int $limit, ?PermissionContext $context,
    ): array {
        [$mod, $noCol, $titleCol] = [$colsSpec['mod'], $colsSpec['no'], $colsSpec['title']];
        if ($context === null || !$this->isSearchAuthorized($mod, $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_' . $mod . '_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term];
        $secSql = $this->buildOwnerScopeClause($mod, $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`{$noCol}`, `r`.`{$titleCol}` FROM `{$table}` `r` WHERE "
            . $this->buildActiveAccessPrefix($table)
            . "(`r`.`{$noCol}` LIKE :q1 OR `r`.`{$titleCol}` LIKE :q2){$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate(self::TR_CANDIDATE_PREFIX . $labelSpec['tr_key'], $labelSpec['fallback']);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => trim(((string) ($row[$noCol] ?? '')) . ' ' . ((string) ($row[$titleCol] ?? ''))),
                'subtext' => $subtext, 'type' => $labelSpec['type'],
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchOpportunities(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('opportunities', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_opportunities_records';
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause('opportunities', $table, $context, $secParams);

        return $this->opportunityRepo->searchOpportunities($query, $limit, $secSql, $secParams);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function searchExtendedModule(string $type, string $query, int $limit, PermissionContext $context): array
    {
        [$modName, $candidateCols, $fallbackSub] = self::EXTENDED_SEARCH_SPECS[$type];
        if (!$this->isSearchAuthorized($modName, $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_' . $modName . '_records';
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $validCols = array_values(array_filter(
            $candidateCols, static fn(string $c): bool => $schemaCols === [] || isset($schemaCols[$c])
        ));
        if ($validCols === []) {
            return [];
        }
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [];
        $likes = [];
        foreach ($validCols as $idx => $col) {
            $pKey = ':eq' . $idx;
            $params[$pKey] = $term;
            $likes[] = "`r`.`{$col}` LIKE {$pKey}";
        }
        $selCols = implode(', ', array_map(static fn(string $c): string => "`r`.`{$c}`", $validCols));
        $secSql = $this->buildOwnerScopeClause($modName, $table, $context, $params);
        $sql = "SELECT `r`.`id`, {$selCols} FROM `{$table}` `r` WHERE " . $this->buildActiveAccessPrefix($table)
            . '(' . implode(' OR ', $likes) . "){$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate(self::TR_CANDIDATE_PREFIX . $type, $fallbackSub);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $parts = [];
            foreach ($validCols as $c) {
                $val = trim((string) ($row[$c] ?? ''));
                if ($val !== '' && !in_array($val, $parts, true)) {
                    $parts[] = $val;
                }
            }
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => $parts !== [] ? implode(' ', $parts) : ('#' . $row['id']),
                'subtext' => $subtext, 'type' => $type,
            ];
        }
        return $results;
    }

    private function isSearchAuthorized(string $moduleName, ?PermissionContext $context): bool
    {
        if ($context === null || !$context->isAuthenticated()
            || !$this->permissionGuard->canView($context, $moduleName, $moduleName)) {
            return false;
        }
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        return !in_array($driver, ['mysql', 'sqlite'], true)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_' . $moduleName . '_records')
                !== [];
    }

    private function translate(string $key, string $fallback): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = trim((string) ($this->translator)($key));
        return $translated !== '' && $translated !== $key ? $translated : $fallback;
    }

    private function buildActiveAccessPrefix(string $table): string
    {
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        return (!$isSqlite || SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access'))
            ? '`r`.`special_access` = 1 AND ' : '';
    }

    private function buildOwnerScopeClause(
        string $moduleName, string $tableName, PermissionContext $context, array &$params,
    ): string {
        $moduleMeta = (new ModuleMetadataHydrator())->hydrateFromRow([
            'id' => 0, 'type' => 'crud', 'name' => $moduleName,
            'label' => ucfirst($moduleName), 'table_name' => $tableName, 'table_alias' => 'r',
        ]);
        return $this->permissionGuard->shouldApplyOwnerScope($moduleMeta, $context)
            ? ' AND ' . $this->securityFilterBuilder->buildOwnerCondition($moduleMeta, $context, $params) : '';
    }
}
