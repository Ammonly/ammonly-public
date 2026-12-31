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
use App\Core\Template\Application\Service\Enricher\TemplateLineItemsEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateRelatedModulesEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateStructureIssuerEnricher;
use App\Core\Template\Application\Service\Enricher\TemplateTicketSlaEnricher;
use App\Core\Template\Application\Service\Locale\TemplateRecipientLocaleDetector;
use App\Core\Template\Domain\Repository\TemplateEnrichmentReadRepositoryInterface;
use App\Core\Template\Domain\Repository\TemplateRecordReadRepositoryInterface;
use App\Core\Template\Infrastructure\Repository\SqlTemplateContextReadRepository;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Metadata-Driven Context and Variable Resolver for Templates with CBAC, active-tier isolation,
 * `special_access = 1` lifecycle filtering, Helpdesk `company_id` isolation, and secret stripping.
 */
final class TemplateVariableResolver implements TemplateVariableResolverInterface
{
    private const string DEFAULT_APP_NAME = 'Ammonly';
    private const string DEFAULT_LOCALE = 'pl';

    private ?PDO $pdo = null;
    private readonly ?TemplateRecordReadRepositoryInterface $injectedRepository;
    private ?PDO $cachedRepoPdo = null;
    private ?TemplateRecordReadRepositoryInterface $cachedPdoRepository = null;
    private readonly TemplateLineItemsEnricher $inventoryEnricher;
    private readonly TemplateCounterpartyEnricher $counterpartyEnricher;
    private readonly TemplateStructureIssuerEnricher $issuerEnricher;
    private readonly TemplateTicketSlaEnricher $ticketSlaEnricher;
    private readonly TemplateRelatedModulesEnricher $relatedModulesEnricher;
    private string $tablePrefix;

    public function __construct(
        PDO|TemplateRecordReadRepositoryInterface|null $pdo = null,
        ?TemplateLineItemsEnricher $inventoryEnricher = null,
        ?TemplateCounterpartyEnricher $counterpartyEnricher = null,
        ?TemplateStructureIssuerEnricher $issuerEnricher = null,
        ?string $tablePrefix = null,
        ?TemplateTicketSlaEnricher $ticketSlaEnricher = null,
        private readonly ?PermissionContext $defaultContext = null,
        private readonly ?PermissionGuard $defaultGuard = null,
        private readonly bool $allowSystemContext = true,
        ?TemplateRelatedModulesEnricher $relatedModulesEnricher = null,
    ) {
        if ($pdo instanceof TemplateRecordReadRepositoryInterface) {
            $this->injectedRepository = $pdo;
            $this->pdo = null;
            $enrichSource = $pdo instanceof TemplateEnrichmentReadRepositoryInterface ? $pdo : null;
        } else {
            $this->injectedRepository = null;
            $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
            $sharedRepo = $this->pdo !== null ? new SqlTemplateContextReadRepository($this->pdo) : null;
            $this->cachedRepoPdo = $this->pdo;
            $this->cachedPdoRepository = $sharedRepo;
            $enrichSource = $sharedRepo;
        }
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix);
        $this->inventoryEnricher = $inventoryEnricher ?? new TemplateLineItemsEnricher($enrichSource);
        $this->counterpartyEnricher = $counterpartyEnricher
            ?? new TemplateCounterpartyEnricher($enrichSource, $this->tablePrefix);
        $this->issuerEnricher = $issuerEnricher
            ?? new TemplateStructureIssuerEnricher($enrichSource, $this->tablePrefix);
        $this->ticketSlaEnricher = $ticketSlaEnricher ?? new TemplateTicketSlaEnricher($this->pdo, $this->tablePrefix);
        $this->relatedModulesEnricher = $relatedModulesEnricher
            ?? new TemplateRelatedModulesEnricher($this->pdo, $this->tablePrefix);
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
        $tplLocale = strtolower(trim((string) ($overrides['template_language_code'] ?? '')));
        unset($overrides['template_language_code']);
        if ($recordId === null || $recordData !== []) {
            $recordData = array_merge($recordData, $overrides);
        }
        $effectiveLocale = in_array($tplLocale, ['pl', 'en'], true)
            ? $tplLocale
            : TemplateRecipientLocaleDetector::detect($recordData);
        if ($recordId === null || $recordData !== []) {
            $recordData = $this->ticketSlaEnricher->enrich($moduleName, $recordId, $recordData);
            $recordData = $this->relatedModulesEnricher->enrich(
                $moduleName,
                $recordId,
                $recordData,
                $activeContext,
                $activeGuard,
                $effectiveLocale
            );
        }
        $issuer = $this->issuerEnricher->resolveIssuer();

        return [
            'record'                  => $recordData,
            'related_modules'         => $recordData['related_modules'] ?? [],
            'related_modules_summary' => $recordData['related_modules_summary'] ?? '',
            'sla'                     => $recordData['sla'] ?? [],
            'contract'                => $recordData['contract'] ?? [], 'csat' => $recordData['csat'] ?? [],
            'issuer'                  => $issuer, 'company' => $issuer,
            'user'                    => $this->buildUserContext($user),
            'system'                  => $this->mergeIssuerSystemContext($issuer),
            'context'                 => [
                'today' => date('Y-m-d'), 'now' => date('Y-m-d H:i:s'), 'date' => date('Y-m-d'),
                'module' => $moduleName, 'record_id' => $recordId,
                'locale' => $effectiveLocale,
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
        $repo = $this->resolveRepository();
        $isDenied = $activeContext !== null && (!$activeContext->isAuthenticated() || $activeGuard === null);
        if ($repo === null || $isDenied) {
            return (new TemplateVariableCatalogResolver())->resolveCatalog($moduleName, []);
        }

        $fields = array_values(array_filter(
            $repo->fetchModuleFieldsCatalog($this->tablePrefix, $moduleName),
            static function (array $f) use ($moduleName, $activeContext, $activeGuard): bool {
                $key = (string) ($f['field_key'] ?? '');
                $safe = $key !== '' && !TemplateRowSecurityFilter::isSensitiveColumn($key);

                return $safe
                    && ($activeContext === null || $activeGuard->canField($activeContext, $moduleName, $key, 'read'));
            }
        ));

        return (new TemplateVariableCatalogResolver())->resolveCatalog($moduleName, $fields);
    }

    private function resolveRepository(): ?TemplateRecordReadRepositoryInterface
    {
        if ($this->injectedRepository !== null) {
            return $this->injectedRepository;
        }
        if ($this->pdo === null) {
            return null;
        }
        if ($this->cachedPdoRepository === null || $this->cachedRepoPdo !== $this->pdo) {
            $this->cachedRepoPdo = $this->pdo;
            $this->cachedPdoRepository = new SqlTemplateContextReadRepository($this->pdo);
        }

        return $this->cachedPdoRepository;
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
        $repo = $this->resolveRepository();
        $allowed = $repo !== null && $this->isActorAuthorized($context, $guard, $moduleName);
        $info = ($allowed && $recordId !== null && $recordId > 0)
            ? $repo->resolveModuleTableAndColumns($this->tablePrefix, $moduleName)
            : null;
        if ($repo === null || $info === null || $recordId === null) {
            return [];
        }

        [$table, $columns] = $info;
        $row = $this->fetchSingleRecordViaRepo($repo, $table, $moduleName, $columns, $recordId, $context, $guard);
        if ($row === null || !TemplateRowSecurityFilter::isRowAccessible($row, $moduleName, $context, $guard)) {
            return [];
        }
        $filtered = TemplateRowSecurityFilter::filterRowFields($row, $moduleName, $context, $guard);
        $enriched = $this->inventoryEnricher->enrich($table, $recordId, $filtered, $moduleName, $context, $guard);

        return $this->counterpartyEnricher->enrich($enriched, $context, $guard);
    }

    /** @param list<string> $columns @return array<string, mixed>|null */
    private function fetchSingleRecordViaRepo(
        TemplateRecordReadRepositoryInterface $repo,
        string $table,
        string $moduleName,
        array $columns,
        int $recordId,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): ?array {
        $selectable = TemplateRowSecurityFilter::filterNonSensitiveColumnNames($columns);
        if ($selectable === []) {
            return null;
        }
        [$companyId, $ownerUid] = $this->resolveQueryScopes($table, $moduleName, $columns, $context, $guard);

        return $repo->fetchAuthorizedRecordRow(
            $table,
            $selectable,
            in_array('special_access', $columns, true),
            $recordId,
            $companyId,
            $ownerUid
        );
    }

    /** @param array<int> $recordIds @return array<int, array<string, mixed>> */
    private function loadRecordsList(
        string $moduleName, array $recordIds = [], ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $repo = $this->resolveRepository();
        $info = ($repo !== null && $this->isActorAuthorized($context, $guard, $moduleName))
            ? $repo->resolveModuleTableAndColumns($this->tablePrefix, $moduleName)
            : null;
        if ($repo === null || $info === null) {
            return [];
        }

        [$table, $columns] = $info;
        $selectable = TemplateRowSecurityFilter::filterNonSensitiveColumnNames($columns);
        [$companyId, $ownerUid] = $this->resolveQueryScopes($table, $moduleName, $columns, $context, $guard);
        $rawRows = $selectable !== []
            ? $repo->fetchAuthorizedRecordList(
                $table,
                $selectable,
                in_array('special_access', $columns, true),
                $recordIds,
                $companyId,
                $ownerUid
            )
            : [];

        $authorized = [];
        foreach ($rawRows as $row) {
            if (TemplateRowSecurityFilter::isRowAccessible($row, $moduleName, $context, $guard)) {
                $authorized[] = TemplateRowSecurityFilter::filterRowFields($row, $moduleName, $context, $guard);
            }
        }

        return $authorized;
    }

    /**
     * @param list<string> $columns
     * @return array{0: int|null, 1: int|null}
     */
    private function resolveQueryScopes(
        string $table,
        string $moduleName,
        array $columns,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        if ($context === null) {
            return [null, null];
        }
        $companyId = ($context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && in_array('company_id', $columns, true))
            ? $context->actorCompanyId
            : null;
        $ownerUid = (in_array('owner', $columns, true)
            && TemplateRowSecurityFilter::shouldScopeByOwner($table, $moduleName, $context, $guard))
            ? $context->actorUserId
            : null;

        return [$companyId, $ownerUid];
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
