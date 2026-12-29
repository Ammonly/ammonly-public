<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextWorkspaceResolverInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailAssociationRecordAuthorizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailContextWorkspaceResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailPolymorphicRelationBridge;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailMessageServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailAssociationRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailAssociationRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailOpportunityLinkRepository;
use Exception;
use PDO;

/** Automatically links email messages with CRM entities via unified `UIType 7008` / `_relations` storage. */
final readonly class EmailContextAssociationService implements EmailContextAssociationServiceInterface
{
    private const string MOD_COMPANIES = 'companies';
    private const string MOD_PARTNERS = 'partners';
    private const string MOD_CONTACTS = 'contacts';
    private const string MOD_PROJECTS = 'projects';
    private const string MOD_CONTRACTS = 'contracts';
    private const string MOD_OPPORTUNITIES = 'opportunities';
    private const string MOD_TICKETS = 'tickets';
    private const string MOD_TASKS = 'project_tasks';
    private EmailContextWorkspaceResolverInterface $crmResolver;
    private EmailAssociationRepositoryInterface $associationRepo;
    private EmailAssociationRecordAuthorizer $authorizer;
    private SqlEmailOpportunityLinkRepository $opportunityLinkRepo;

    public function __construct(
        private PDO $pdo, private WebmailMessageServiceInterface $messageService,
        ?string $tablePrefix = null, ?EmailContextWorkspaceResolverInterface $crmResolver = null,
        ?EmailAssociationRepositoryInterface $associationRepo = null, ?PermissionGuard $permissionGuard = null,
        private ?PermissionContext $permissionContext = null, ?EmailAssociationRecordAuthorizer $authorizer = null,
        ?SqlEmailOpportunityLinkRepository $opportunityLinkRepo = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $accessPrefix = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($resolvedPrefix)?->prefix()
            ?? \App\Core\Tier\Domain\Model\AppTier::panel()->prefix();
        $guard = $permissionGuard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($this->pdo, tablePrefix: $accessPrefix),
            new \App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $this->pdo, tablePrefix: $accessPrefix
            )
        );
        $this->crmResolver = $crmResolver ?? new EmailContextWorkspaceResolver(
            $this->pdo, $resolvedPrefix, null, null, null, null, $guard
        );
        $this->associationRepo = $associationRepo ?? new SqlEmailAssociationRepository($this->pdo, $resolvedPrefix);
        $this->authorizer = $authorizer ?? new EmailAssociationRecordAuthorizer($this->pdo, $resolvedPrefix, $guard);
        $this->opportunityLinkRepo = $opportunityLinkRepo
            ?? new SqlEmailOpportunityLinkRepository($this->pdo, $resolvedPrefix);
    }

    /** {@inheritdoc} */
    public function detectAndAssociate(
        int $mailboxId, string $folder, string $uid, int $userId,
        bool $forceRefresh = false, ?PermissionContext $context = null,
    ): array {
        $effectiveContext = $context ?? $this->permissionContext;
        $detail = ($effectiveContext !== null && $effectiveContext->isAuthenticated())
            ? $this->fetchMessageDetailOrNull($mailboxId, $userId, $folder, $uid)
            : null;
        if ($detail === null || $effectiveContext === null) {
            return $this->buildEmptyResult();
        }

        $emailRecordId = $this->associationRepo->findExistingEmailId(
            $mailboxId, $detail->summary->messageId,
            $this->cleanEmail($detail->summary->fromEmail), $detail->summary->subject, $userId
        );
        if ($emailRecordId !== null && !$forceRefresh) {
            return $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
        }

        return $this->detectAndPersistEntities($detail, $mailboxId, $userId, $emailRecordId, $effectiveContext);
    }

    /** @return array<string, mixed> */
    private function detectAndPersistEntities(
        MailMessageDetailDto $detail, int $mailboxId, int $userId, ?int $emailRecordId, PermissionContext $context,
    ): array {
        $fromEmail = $this->cleanEmail($detail->summary->fromEmail);
        $toEmails = $this->cleanEmails($detail->summary->to);
        $allAddresses = array_values(array_unique(array_filter([$fromEmail, ...$toEmails])));
        $subject = $detail->summary->subject;
        $textBody = $detail->textBody;

        $contact = $this->resolveAuthorizedEntity(
            self::MOD_CONTACTS, fn(): ?array => $this->crmResolver->resolveContact($allAddresses), $context
        );
        $company = $this->resolveAuthorizedEntity(
            self::MOD_COMPANIES,
            fn(): ?array => $this->crmResolver->resolveCompany($contact['id'] ?? null, $allAddresses), $context
        );
        $partner = $this->resolveAuthorizedEntity(
            self::MOD_PARTNERS, fn(): ?array => $this->crmResolver->resolvePartner($allAddresses), $context
        );
        $subprocess = $this->resolveAuthorizedSubprocess($subject, $textBody, $company['id'] ?? null, $context);
        $process = $this->resolveAuthorizedProcess($subprocess, $company['id'] ?? null, $subject, $textBody, $context);
        if ($company === null && $partner === null && $contact === null
            && $process === null && $subprocess === null && $emailRecordId === null) {
            return $this->buildEmptyResult();
        }
        $savedId = $this->associationRepo->persistAssociations($emailRecordId, $mailboxId, $detail, [
            'company_id' => $company['id'] ?? null, 'partner_id' => $partner['id'] ?? null,
            'contact_id' => $contact['id'] ?? null, 'subprocess' => $subprocess, 'process' => $process,
        ], $userId);
        if ($savedId > 0 && ($process['type'] ?? '') === 'opportunity' && !empty($process['id'])) {
            $this->opportunityLinkRepo->linkOpportunity($savedId, (int) $process['id']);
        }
        return $this->formatResult($company, $partner, $contact, $process, $subprocess, $savedId);
    }

    private function resolveAuthorizedEntity(string $module, callable $resolver, PermissionContext $context): ?array
    {
        return $this->authorizer->canViewRelation($module, $context)
            ? $this->authorizer->filterScopedEntity($resolver(), $module, $context) : null;
    }

    private function resolveAuthorizedSubprocess(
        string $subject, string $textBody, ?int $companyId, PermissionContext $context,
    ): ?array {
        $canAny = $this->authorizer->canViewRelation(self::MOD_TICKETS, $context)
            || $this->authorizer->canViewRelation(self::MOD_TASKS, $context);
        $subprocess = $canAny ? $this->crmResolver->resolveSubprocess($subject, $textBody, $companyId) : null;
        if ($subprocess === null) {
            return null;
        }
        $module = ($subprocess['type'] ?? '') === 'task' ? self::MOD_TASKS : self::MOD_TICKETS;

        return $this->authorizer->canViewRelation($module, $context)
            ? $this->authorizer->filterScopedEntity($subprocess, $module, $context) : null;
    }

    private function resolveAuthorizedProcess(
        ?array $subprocess, ?int $companyId, string $subject, string $textBody, PermissionContext $context,
    ): ?array {
        $canAny = $this->authorizer->canViewRelation(self::MOD_PROJECTS, $context)
            || $this->authorizer->canViewRelation(self::MOD_CONTRACTS, $context)
            || $this->authorizer->canViewRelation(self::MOD_OPPORTUNITIES, $context);
        $process = $canAny ? $this->crmResolver->resolveProcess($subprocess, $companyId, $subject, $textBody) : null;
        if ($process === null) {
            return null;
        }
        $module = match ($process['type'] ?? '') {
            'contract' => self::MOD_CONTRACTS, 'opportunity' => self::MOD_OPPORTUNITIES, default => self::MOD_PROJECTS,
        };

        return $this->authorizer->canViewRelation($module, $context)
            ? $this->authorizer->filterScopedEntity($process, $module, $context) : null;
    }

    /** {@inheritdoc} */
    public function linkRelation(
        int $mailboxId, string $folder, string $uid, string $relationType,
        int $recordId, int $userId, ?PermissionContext $context = null,
    ): array {
        $effectiveContext = $context ?? $this->permissionContext;
        $targetModule = EmailPolymorphicRelationBridge::RELATION_MODULE_MAP[$relationType] ?? null;
        if (
            $effectiveContext === null || !$effectiveContext->isAuthenticated() || $targetModule === null
            || !$this->authorizer->canAccessTargetRecord($targetModule, $recordId, $effectiveContext)
        ) {
            return $this->buildEmptyResult();
        }

        $detail = $this->fetchMessageDetailOrNull($mailboxId, $userId, $folder, $uid);
        if ($detail === null) {
            return $this->buildEmptyResult();
        }
        $emailRecordId = $this->associationRepo->findExistingEmailId(
            $mailboxId, $detail->summary->messageId,
            $this->cleanEmail($detail->summary->fromEmail), $detail->summary->subject, $userId
        ) ?? $this->associationRepo->persistAssociations(null, $mailboxId, $detail, [], $userId);
        if ($emailRecordId > 0) {
            $this->applyRelationLink($emailRecordId, $relationType, $targetModule, $recordId, $mailboxId, $userId);
        }
        return $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
    }

    private function applyRelationLink(
        int $emailRecordId, string $relationType, string $targetModule, int $recordId, int $mailboxId, int $userId,
    ): void {
        [$slotKey] = EmailPolymorphicRelationBridge::MODULE_TO_SLOT_AND_UITYPE[$targetModule] ?? ['', ''];
        if ($slotKey !== '') {
            $this->associationRepo->syncPolymorphicSlot(
                $emailRecordId, $slotKey, $targetModule, $recordId, $mailboxId, $userId
            );
        }
        if ($targetModule === self::MOD_OPPORTUNITIES) {
            $this->associationRepo->executeUnlink($emailRecordId, 'process', $mailboxId, $userId);
            $this->associationRepo->syncPolymorphicSlot(
                $emailRecordId, 'process_ref', $targetModule, $recordId, $mailboxId, $userId
            );
            $this->opportunityLinkRepo->linkOpportunity($emailRecordId, $recordId);
            return;
        }
        $column = match ($relationType) {
            'company', 'companies' => 'company_id', 'partner', 'partners' => 'partner_id',
            'contact', 'contacts' => 'contact_id', 'project', 'projects', 'process' => 'project_id',
            'contract', 'contracts' => 'contract_id', 'ticket', 'tickets', 'subprocess' => 'ticket_id',
            'task', 'project_tasks' => 'task_id', default => null,
        };
        if ($column !== null) {
            $this->associationRepo->updateRelationColumn($emailRecordId, $column, $recordId, $mailboxId, $userId);
            if (in_array($column, ['project_id', 'contract_id'], true)) {
                $this->opportunityLinkRepo->unlinkOpportunity($emailRecordId);
            }
        } elseif ($slotKey === 'process_ref') {
            $this->opportunityLinkRepo->unlinkOpportunity($emailRecordId);
        }
    }

    public function unlinkRelation(
        int $mailboxId, string $folder, string $uid, string $relationType,
        int $userId, ?PermissionContext $context = null,
    ): array {
        $effectiveContext = $context ?? $this->permissionContext;
        $detail = ($effectiveContext !== null && $effectiveContext->isAuthenticated())
            ? $this->fetchMessageDetailOrNull($mailboxId, $userId, $folder, $uid) : null;
        if ($detail === null || $effectiveContext === null) {
            return $this->buildEmptyResult();
        }
        $emailRecordId = $this->associationRepo->findExistingEmailId(
            $mailboxId, $detail->summary->messageId,
            $this->cleanEmail($detail->summary->fromEmail), $detail->summary->subject, $userId
        );
        if ($emailRecordId === null) {
            return $this->buildEmptyResult();
        }
        $this->associationRepo->executeUnlink(
            $emailRecordId, $relationType === 'opportunity' ? 'process' : $relationType, $mailboxId, $userId
        );
        if (in_array($relationType, ['process', 'opportunity', 'campaign', 'all'], true)) {
            $this->opportunityLinkRepo->unlinkOpportunity($emailRecordId);
        }
        return $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
    }

    private function fetchMessageDetailOrNull(
        int $mailboxId, int $userId, string $folder, string $uid,
    ): ?MailMessageDetailDto {
        try {
            return $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
        } catch (Exception $e) {
            error_log('[EmailContextAssociationService] getMessageDetail failed: ' . $e->getMessage());
            return null;
        }
    }

    private function loadPersistedAssociations(
        int $emailRecordId, PermissionContext $context, ?int $mailboxId = null, ?int $userId = null,
    ): array {
        $row = $this->associationRepo->loadAssociationRow($emailRecordId, $mailboxId, $userId);
        if ($row === null) {
            return $this->buildEmptyResult();
        }
        $r = $this->crmResolver;
        $cid = (int) ($row['company_id'] ?? 0);
        $pid = (int) ($row['partner_id'] ?? 0);
        $company = $this->fetchEntity($cid, 'companies', $r->fetchCompanyRecord(...), $context);
        $partner = $this->fetchEntity($pid, 'partners', $r->fetchPartnerRecord(...), $context);
        [, $supplier] = ($company === null && $partner === null && !empty($row['related_party_ref']))
            ? $this->assignPolymorphicParty((string) $row['related_party_ref'], $context, $company, $partner)
            : ['', null];
        $ctid = (int) ($row['contact_id'] ?? 0);
        $contact = $this->fetchEntity($ctid, 'contacts', $r->fetchContactRecord(...), $context);
        if ($contact === null && !empty($row['contact_ref'])) {
            [, $contact] = $this->resolveRefEntity((string) $row['contact_ref'], $context);
        }
        $subprocess = !empty($row['ticket_id'])
            ? $this->fetchEntity((int) $row['ticket_id'], self::MOD_TICKETS, $r->fetchTicketRecord(...), $context)
            : $this->fetchEntity((int) ($row['task_id'] ?? 0), self::MOD_TASKS, $r->fetchTaskRecord(...), $context);
        if ($subprocess === null && !empty($row['subprocess_ref'])) {
            [, $subprocess] = $this->resolveRefEntity((string) $row['subprocess_ref'], $context);
        }
        return $this->formatResult(
            $company, $partner, $contact, $this->resolvePersistedProcess($row, $emailRecordId, $context),
            $subprocess, $emailRecordId, $supplier
        );
    }

    private function resolvePersistedProcess(array $row, int $emailRecordId, PermissionContext $context): ?array
    {
        $r = $this->crmResolver;
        $direct = $this->resolveDirectProcessColumn($row, $r, $context);
        if ($direct === null && !empty($row['process_ref'])) {
            [, $direct] = $this->resolveRefEntity((string) $row['process_ref'], $context);
        }
        if ($direct !== null) {
            return $direct;
        }
        $oppId = $this->opportunityLinkRepo->findLinkedOpportunityId($emailRecordId);
        return $oppId !== null
            ? $this->fetchEntity($oppId, self::MOD_OPPORTUNITIES, $r->fetchOpportunityRecord(...), $context) : null;
    }

    private function resolveDirectProcessColumn(
        array $row, EmailContextWorkspaceResolverInterface $r, PermissionContext $ctx,
    ): ?array {
        if (!empty($row['project_id'])) {
            return $this->fetchEntity((int) $row['project_id'], self::MOD_PROJECTS, $r->fetchProjectRecord(...), $ctx);
        }
        return !empty($row['contract_id'])
            ? $this->fetchEntity((int) $row['contract_id'], self::MOD_CONTRACTS, $r->fetchContractRecord(...), $ctx)
            : null;
    }

    private function assignPolymorphicParty(
        string $rawRef, PermissionContext $context, ?array &$company, ?array &$partner,
    ): array {
        [$pMod, $pEntity] = $this->resolveRefEntity($rawRef, $context);
        if ($pMod === 'companies') {
            $company = $pEntity;
        } elseif ($pMod === 'partners') {
            $partner = $pEntity;
        }
        return [$pMod, $pMod === 'suppliers' ? $pEntity : null];
    }

    private function resolveRefEntity(string $rawRef, PermissionContext $context): array
    {
        if (!str_contains($rawRef, ':')) {
            return ['', null];
        }
        [$mod, $idStr] = explode(':', $rawRef, 2);
        $id = (int) $idStr;
        if ($id <= 0 || !isset(EmailPolymorphicRelationBridge::MODULE_TO_SLOT_AND_UITYPE[$mod])) {
            return [$mod, null];
        }
        [, $uiType] = EmailPolymorphicRelationBridge::MODULE_TO_SLOT_AND_UITYPE[$mod];
        $r = $this->crmResolver;
        $entity = match ($mod) {
            'companies' => $this->fetchEntity($id, $mod, $r->fetchCompanyRecord(...), $context),
            'partners' => $this->fetchEntity($id, $mod, $r->fetchPartnerRecord(...), $context),
            'contacts' => $this->fetchEntity($id, $mod, $r->fetchContactRecord(...), $context),
            'tickets' => $this->fetchEntity($id, $mod, $r->fetchTicketRecord(...), $context),
            'project_tasks' => $this->fetchEntity($id, $mod, $r->fetchTaskRecord(...), $context),
            'projects' => $this->fetchEntity($id, $mod, $r->fetchProjectRecord(...), $context),
            'contracts' => $this->fetchEntity($id, $mod, $r->fetchContractRecord(...), $context),
            'opportunities' => $this->fetchEntity($id, $mod, $r->fetchOpportunityRecord(...), $context),
            default => $this->fetchEntity(
                $id, $mod,
                fn(int $rid): ?array => $this->associationRepo->fetchGenericTargetSummary($mod, $rid, $uiType),
                $context
            ),
        };
        return [$mod, $entity];
    }

    private function fetchEntity(int $id, string $module, callable $fetcher, PermissionContext $context): ?array
    {
        return ($id > 0 && $this->authorizer->canViewRelation($module, $context))
            ? $this->authorizer->filterScopedEntity($fetcher($id), $module, $context) : null;
    }

    private function formatResult(
        ?array $company, ?array $partner, ?array $contact, ?array $process, ?array $subprocess,
        ?int $savedId, ?array $supplier = null,
    ): array {
        $entities = [$company, $partner, $supplier, $contact, $process, $subprocess];
        $count = count(array_filter($entities, static fn($v): bool => $v !== null));
        return [
            'company' => $company, 'partner' => $partner, 'supplier' => $supplier, 'contact' => $contact,
            'process' => $process, 'subprocess' => $subprocess, 'email_record_id' => $savedId,
            'associations_count' => $count, 'has_associations' => $count > 0,
        ];
    }

    private function buildEmptyResult(): array
    {
        return $this->formatResult(null, null, null, null, null, null, null);
    }

    private function cleanEmail(string $email): string
    {
        return strtolower(trim(trim($email), '<>'));
    }

    private function cleanEmails(array $emails): array
    {
        return array_values(array_filter(array_map(fn(mixed $e): string => $this->cleanEmail((string) $e), $emails)));
    }
}
