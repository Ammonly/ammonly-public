<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailCandidateSearchRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailCandidateSearchRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailOpportunityLinkRepository;
use Closure;
use PDO;

/** Searches CBAC/BOLA-authorized CRM candidate records for manual email association typeahead across tiers. */
final readonly class EmailCandidateSearchService
{
    private const string TR_CANDIDATE_PREFIX = 'webmail.candidate.';
    private const array TYPE_MODULE_MAP = [
        'contact'     => 'contacts',
        'company'     => 'companies',
        'partner'     => 'partners',
        'supplier'    => 'suppliers',
        'project'     => 'projects',
        'contract'    => 'contracts',
        'opportunity' => 'opportunities',
        'campaign'    => 'campaigns',
        'task'        => 'project_tasks',
        'stage'       => 'project_stages',
        'ticket'      => 'tickets',
        'quote'       => 'quotes',
        'order'       => 'orders',
        'invoice'     => 'invoices',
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
    private EmailCandidateSearchRepositoryInterface $candidateRepo;

    public function __construct(
        PDO $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        private ?Closure $translator = null,
        ?SqlEmailOpportunityLinkRepository $opportunityRepo = null,
        ?EmailCandidateSearchRepositoryInterface $candidateRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $pfx = $this->tablePrefix;
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            new SqlAccessRepository($pdo, tablePrefix: $pfx),
            new SqlProfilePermissionRepository($pdo, tablePrefix: $pfx)
        );
        $this->securityFilterBuilder = $securityFilterBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
        $this->opportunityRepo = $opportunityRepo ?? new SqlEmailOpportunityLinkRepository($pdo, $pfx);
        $this->candidateRepo = $candidateRepo ?? new SqlEmailCandidateSearchRepository($pdo, $pfx);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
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
        string $type,
        string $query,
        int $safeLimit,
        PermissionContext $context,
    ): array {
        return isset(self::EXTENDED_SEARCH_SPECS[$type])
            ? $this->searchExtendedModule($type, $query, $safeLimit, $context)
            : $this->dispatchCoreTypeSearch($type, $query, $safeLimit, $context);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function dispatchCoreTypeSearch(
        string $type,
        string $query,
        int $safeLimit,
        PermissionContext $context,
    ): array {
        return match ($type) {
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
        if ($context === null || !$this->isSearchAuthorized('contacts', $context)) {
            return [];
        }
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause('contacts', $context, $secParams);

        return $this->candidateRepo->searchContacts($query, $limit, $secSql, $secParams);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchCompanies(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if ($context === null || !$this->isSearchAuthorized('companies', $context)) {
            return [];
        }
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause('companies', $context, $secParams);
        $defaultLabel = $this->translate(self::TR_CANDIDATE_PREFIX . 'company', 'Company');

        return $this->candidateRepo->searchCompanies($query, $limit, $defaultLabel, $secSql, $secParams);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchPartners(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if ($context === null || !$this->isSearchAuthorized('partners', $context)) {
            return [];
        }
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause('partners', $context, $secParams);
        $defaultLabel = $this->translate(self::TR_CANDIDATE_PREFIX . 'partner', 'Partner');

        return $this->candidateRepo->searchPartners($query, $limit, $defaultLabel, $secSql, $secParams);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchProjects(string $q, int $l, ?PermissionContext $c = null): array
    {
        $spec = [
            'type' => 'project',
            'mod'  => 'projects',
            'cols' => ['project_name'],
            'tr'   => 'project',
            'fb'   => 'Project',
        ];

        return $this->searchConfiguredModule($spec, $q, $l, $c);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchContracts(string $q, int $l, ?PermissionContext $c = null): array
    {
        $spec = [
            'type' => 'contract',
            'mod'  => 'contracts',
            'cols' => ['contract_name'],
            'tr'   => 'contract',
            'fb'   => 'Contract',
        ];

        return $this->searchConfiguredModule($spec, $q, $l, $c);
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchTasks(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchConfiguredModule(
            [
                'type' => 'task',
                'mod'  => 'project_tasks',
                'cols' => ['internal_number', 'task_name'],
                'tr'   => 'project_task',
                'fb'   => 'Project task',
            ],
            $q,
            $l,
            $c
        );
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchTickets(string $q, int $l, ?PermissionContext $c = null): array
    {
        return $this->searchConfiguredModule(
            [
                'type' => 'ticket',
                'mod'  => 'tickets',
                'cols' => ['ticket_no', 'subject'],
                'tr'   => 'support_ticket',
                'fb'   => 'Support ticket',
            ],
            $q,
            $l,
            $c
        );
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    public function searchOpportunities(string $query, int $limit, ?PermissionContext $context = null): array
    {
        if ($context === null || !$this->isSearchAuthorized('opportunities', $context)) {
            return [];
        }
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause('opportunities', $context, $secParams);

        return $this->opportunityRepo->searchOpportunities($query, $limit, $secSql, $secParams);
    }

    /**
     * @param array{type: string, mod: string, cols: list<string>, tr: string, fb: string} $spec
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    private function searchConfiguredModule(
        array $spec,
        string $query,
        int $limit,
        ?PermissionContext $context,
        bool $filterSchema = false,
    ): array {
        if ($context === null || !$this->isSearchAuthorized($spec['mod'], $context)) {
            return [];
        }
        $secParams = [];
        $secSql = $this->buildOwnerScopeClause($spec['mod'], $context, $secParams);
        $subtext = $this->translate(self::TR_CANDIDATE_PREFIX . $spec['tr'], $spec['fb']);

        return $this->candidateRepo->searchModuleCandidates(
            $spec['type'],
            $spec['mod'],
            $spec['cols'],
            $query,
            $limit,
            $subtext,
            [
                'owner_scope_sql'    => $secSql,
                'owner_scope_params' => $secParams,
                'filter_schema'      => $filterSchema,
            ]
        );
    }

    /** @return list<array{id: int, name: string, subtext: string, type: string}> */
    private function searchExtendedModule(string $type, string $query, int $limit, PermissionContext $context): array
    {
        [$modName, $candidateCols, $fallbackSub] = self::EXTENDED_SEARCH_SPECS[$type];

        return $this->searchConfiguredModule(
            ['type' => $type, 'mod' => $modName, 'cols' => $candidateCols, 'tr' => $type, 'fb' => $fallbackSub],
            $query,
            $limit,
            $context,
            true
        );
    }

    private function isSearchAuthorized(string $moduleName, ?PermissionContext $context): bool
    {
        return $context !== null
            && $context->isAuthenticated()
            && $this->permissionGuard->canView($context, $moduleName, $moduleName)
            && $this->candidateRepo->isModuleTableAvailable($moduleName);
    }

    private function translate(string $key, string $fallback): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = trim((string) ($this->translator)($key));

        return $translated !== '' && $translated !== $key ? $translated : $fallback;
    }

    /** @param array<string, mixed> $params */
    private function buildOwnerScopeClause(string $moduleName, PermissionContext $context, array &$params): string
    {
        $tableName = $this->tablePrefix . 'mod_' . $moduleName . '_records';
        $moduleMeta = (new ModuleMetadataHydrator())->hydrateFromRow([
            'id'          => 0,
            'type'        => 'crud',
            'name'        => $moduleName,
            'label'       => ucfirst($moduleName),
            'table_name'  => $tableName,
            'table_alias' => 'r',
        ]);

        return $this->permissionGuard->shouldApplyOwnerScope($moduleMeta, $context)
            ? ' AND ' . $this->securityFilterBuilder->buildOwnerCondition($moduleMeta, $context, $params)
            : '';
    }
}
