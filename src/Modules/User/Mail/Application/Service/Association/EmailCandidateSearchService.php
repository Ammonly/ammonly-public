<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Infrastructure\Repository\SqlEmailOpportunityLinkRepository;
use Closure;
use PDO;

/**
 * Searches CRM candidate records for manual email association typeahead across tiers (p_, h_, c_, s_),
 * enforcing `special_access = 1`, `PermissionGuard::canView`, and `SecurityFilterClauseBuilder`.
 *
 * @package App\Modules\Mail\Application\Service\Association
 */
final readonly class EmailCandidateSearchService
{
    private const array TYPE_MODULE_MAP = [
        'contact'     => 'contacts',
        'company'     => 'companies',
        'partner'     => 'partners',
        'project'     => 'projects',
        'contract'    => 'contracts',
        'opportunity' => 'opportunities',
        'task'        => 'project_tasks',
        'ticket'      => 'tickets',
    ];

    private string $tablePrefix;
    private PermissionGuard $permissionGuard;
    private SecurityFilterClauseBuilder $securityFilterBuilder;
    private SqlEmailOpportunityLinkRepository $opportunityRepo;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        private ?Closure $translator = null,
        ?SqlEmailOpportunityLinkRepository $opportunityRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository(
                $this->pdo,
                tablePrefix: $this->tablePrefix
            ),
            new \App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $this->pdo,
                tablePrefix: $this->tablePrefix
            )
        );
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
        $this->opportunityRepo = $opportunityRepo
            ?? new SqlEmailOpportunityLinkRepository($this->pdo, $this->tablePrefix);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function search(
        string $type,
        string $query,
        int $limit = 8,
        ?PermissionContext $context = null
    ): array {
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
            : match ($type) {
                'contact'     => $this->searchContacts($query, $safeLimit, $context),
                'company'     => $this->searchCompanies($query, $safeLimit, $context),
                'partner'     => $this->searchPartners($query, $safeLimit, $context),
                'project'     => $this->searchProjects($query, $safeLimit, $context),
                'contract'    => $this->searchContracts($query, $safeLimit, $context),
                'opportunity' => $this->searchOpportunities($query, $safeLimit, $context),
                'task'        => $this->searchTasks($query, $safeLimit, $context),
                'ticket'      => $this->searchTickets($query, $safeLimit, $context),
                default       => [],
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
        $defaultLabel = $this->translate('webmail.candidate.company', 'Company');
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
        $defaultLabel = $this->translate('webmail.candidate.partner', 'Partner');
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

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchProjects(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('projects', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_projects_records';
        $params = [':q' => SqlParameterSanitizer::likeContains($query)];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('projects', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`project_name` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}`r`.`project_name` LIKE :q{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate('webmail.candidate.project', 'Project');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row['project_name'] ?? ''),
                'subtext' => $subtext, 'type' => 'project',
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchTasks(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('project_tasks', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_project_tasks_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('project_tasks', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`internal_number`, `r`.`task_name` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}"
            . "(`r`.`internal_number` LIKE :q1 OR `r`.`task_name` LIKE :q2){$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate('webmail.candidate.project_task', 'Project task');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $no = !empty($row['internal_number']) ? (string) $row['internal_number'] . ' ' : '';
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => $no . (string) ($row['task_name'] ?? ''),
                'subtext' => $subtext, 'type' => 'task',
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchTickets(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('tickets', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_tickets_records';
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('tickets', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`ticket_no`, `r`.`subject` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}"
            . "(`r`.`ticket_no` LIKE :q1 OR `r`.`subject` LIKE :q2){$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate('webmail.candidate.support_ticket', 'Support ticket');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => trim(((string) ($row['ticket_no'] ?? '')) . ' ' . ((string) ($row['subject'] ?? ''))),
                'subtext' => $subtext, 'type' => 'ticket',
            ];
        }
        return $results;
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchContracts(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if (!$this->isSearchAuthorized('contracts', $context)) {
            return [];
        }
        $table = $this->tablePrefix . 'mod_contracts_records';
        $params = [':q' => SqlParameterSanitizer::likeContains($query)];
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $secSql = $this->buildOwnerScopeClause('contracts', $table, $context, $params);
        $sql = "SELECT `r`.`id`, `r`.`contract_name` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}`r`.`contract_name` LIKE :q{$secSql} LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $subtext = $this->translate('webmail.candidate.contract', 'Contract');
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = [
                'id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row['contract_name'] ?? ''),
                'subtext' => $subtext, 'type' => 'contract',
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

    private function isSearchAuthorized(string $moduleName, ?PermissionContext $context): bool
    {
        if (
            $context === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canView($context, $moduleName, $moduleName)
        ) {
            return false;
        }
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (in_array($driver, ['mysql', 'sqlite'], true)) {
            $table = $this->tablePrefix . 'mod_' . $moduleName . '_records';
            return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
        }

        return true;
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
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
                ? '`r`.`special_access` = 1 AND '
                : '';
        }

        return '`r`.`special_access` = 1 AND ';
    }

    /** @param array<string, mixed> $params */
    private function buildOwnerScopeClause(
        string $moduleName,
        string $tableName,
        PermissionContext $context,
        array &$params
    ): string {
        $moduleMeta = (new ModuleMetadataHydrator())->hydrateFromRow([
            'id' => 0, 'type' => 'crud', 'name' => $moduleName,
            'label' => ucfirst($moduleName), 'table_name' => $tableName, 'table_alias' => 'r',
        ]);

        return $this->permissionGuard->shouldApplyOwnerScope($moduleMeta, $context)
            ? ' AND ' . $this->securityFilterBuilder->buildOwnerCondition($moduleMeta, $context, $params)
            : '';
    }
}
