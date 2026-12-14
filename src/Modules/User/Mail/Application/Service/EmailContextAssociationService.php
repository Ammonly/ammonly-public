<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Mail\Application\Contract\EmailContextCrmResolverInterface;
use App\Modules\Mail\Application\Service\Association\EmailAssociationRecordAuthorizer;
use App\Modules\Mail\Application\Service\Association\EmailContextCrmResolver;
use App\Modules\Mail\Application\Service\Association\SqlEmailAssociationRepository;
use App\Modules\Mail\Domain\Contract\WebmailMessageServiceInterface;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use App\Modules\Mail\Infrastructure\Repository\SqlEmailOpportunityLinkRepository;
use Exception;
use PDO;

/** Automatically links email messages with CRM entities and enforces CBAC + record-level ownership scopes. */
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

    private const array RELATION_MODULE_MAP = [
        'company' => self::MOD_COMPANIES, 'partner' => self::MOD_PARTNERS, 'contact' => self::MOD_CONTACTS,
        'project' => self::MOD_PROJECTS, 'contract' => self::MOD_CONTRACTS, 'opportunity' => self::MOD_OPPORTUNITIES,
        'ticket' => self::MOD_TICKETS, 'task' => self::MOD_TASKS,
        'process' => self::MOD_PROJECTS, 'subprocess' => self::MOD_TICKETS,
    ];

    private EmailContextCrmResolverInterface $crmResolver;
    private SqlEmailAssociationRepository $associationRepo;
    private EmailAssociationRecordAuthorizer $authorizer;
    private SqlEmailOpportunityLinkRepository $opportunityLinkRepo;

    public function __construct(
        private PDO $pdo,
        private WebmailMessageServiceInterface $messageService,
        ?string $tablePrefix = null,
        ?EmailContextCrmResolverInterface $crmResolver = null,
        ?SqlEmailAssociationRepository $associationRepo = null,
        ?PermissionGuard $permissionGuard = null,
        private ?PermissionContext $permissionContext = null,
        ?EmailAssociationRecordAuthorizer $authorizer = null,
        ?SqlEmailOpportunityLinkRepository $opportunityLinkRepo = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $accessPrefix = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($resolvedPrefix)?->prefix()
            ?? \App\Core\Tier\Domain\Model\AppTier::panel()->prefix();
        $guard = $permissionGuard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository(
                $this->pdo,
                tablePrefix: $accessPrefix
            ),
            new \App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $this->pdo,
                tablePrefix: $accessPrefix
            )
        );
        $this->crmResolver = $crmResolver ?? new EmailContextCrmResolver(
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
            $existing = $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
            if ($existing['has_associations']) {
                return $existing;
            }
        }

        return $this->detectAndPersistEntities($detail, $mailboxId, $userId, $emailRecordId, $effectiveContext);
    }

    /** @return array<string, mixed> */
    private function detectAndPersistEntities(
        MailMessageDetailDto $detail, int $mailboxId, int $userId, ?int $emailRecordId, PermissionContext $context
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
            fn(): ?array => $this->crmResolver->resolveCompany($contact['id'] ?? null, $allAddresses),
            $context
        );
        $partner = $this->resolveAuthorizedEntity(
            self::MOD_PARTNERS, fn(): ?array => $this->crmResolver->resolvePartner($allAddresses), $context
        );
        $subprocess = $this->resolveAuthorizedSubprocess($subject, $textBody, $company['id'] ?? null, $context);
        $process = $this->resolveAuthorizedProcess($subprocess, $company['id'] ?? null, $subject, $textBody, $context);

        $savedId = $this->associationRepo->persistAssociations($emailRecordId, $mailboxId, $detail, [
            'company_id' => $company['id'] ?? null, 'partner_id' => $partner['id'] ?? null,
            'contact_id' => $contact['id'] ?? null, 'subprocess' => $subprocess, 'process' => $process,
        ], $userId);
        if ($savedId > 0 && ($process['type'] ?? '') === 'opportunity' && !empty($process['id'])) {
            $this->opportunityLinkRepo->linkOpportunity($savedId, (int) $process['id']);
        }

        return $this->formatResult($company, $partner, $contact, $process, $subprocess, $savedId);
    }

    /**
     * @param callable(): ?array<string, mixed> $resolver
     * @return array<string, mixed>|null
     */
    private function resolveAuthorizedEntity(string $module, callable $resolver, PermissionContext $context): ?array
    {
        return $this->authorizer->canViewRelation($module, $context)
            ? $this->authorizer->filterScopedEntity($resolver(), $module, $context)
            : null;
    }

    /** @return array<string, mixed>|null */
    private function resolveAuthorizedSubprocess(
        string $subject, string $textBody, ?int $companyId, PermissionContext $context
    ): ?array {
        $canAny = $this->authorizer->canViewRelation(self::MOD_TICKETS, $context)
            || $this->authorizer->canViewRelation(self::MOD_TASKS, $context);
        $subprocess = $canAny ? $this->crmResolver->resolveSubprocess($subject, $textBody, $companyId) : null;
        if ($subprocess === null) {
            return null;
        }
        $module = ($subprocess['type'] ?? '') === 'task' ? self::MOD_TASKS : self::MOD_TICKETS;

        return $this->authorizer->canViewRelation($module, $context)
            ? $this->authorizer->filterScopedEntity($subprocess, $module, $context)
            : null;
    }

    /**
     * @param array<string, mixed>|null $subprocess
     * @return array<string, mixed>|null
     */
    private function resolveAuthorizedProcess(
        ?array $subprocess, ?int $companyId, string $subject, string $textBody, PermissionContext $context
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
            ? $this->authorizer->filterScopedEntity($process, $module, $context)
            : null;
    }

    /** {@inheritdoc} */
    public function linkRelation(
        int $mailboxId, string $folder, string $uid, string $relationType,
        int $recordId, int $userId, ?PermissionContext $context = null,
    ): array {
        $effectiveContext = $context ?? $this->permissionContext;
        $targetModule = self::RELATION_MODULE_MAP[$relationType] ?? null;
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

        $emailRecordId = $this->resolveOrCreateEmailRecordId($mailboxId, $detail, $userId);
        if ($emailRecordId > 0) {
            $this->applyRelationLink($emailRecordId, $relationType, $recordId, $mailboxId, $userId);
        }

        return $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
    }

    private function resolveOrCreateEmailRecordId(int $mailboxId, MailMessageDetailDto $detail, int $userId): int
    {
        $existingId = $this->associationRepo->findExistingEmailId(
            $mailboxId, $detail->summary->messageId,
            $this->cleanEmail($detail->summary->fromEmail), $detail->summary->subject, $userId
        );

        return $existingId ?? $this->associationRepo->persistAssociations(null, $mailboxId, $detail, [], $userId);
    }

    private function applyRelationLink(
        int $emailRecordId, string $relationType, int $recordId, int $mailboxId, int $userId
    ): void {
        if ($relationType === 'opportunity') {
            $this->associationRepo->executeUnlink($emailRecordId, 'process', $mailboxId, $userId);
            $this->opportunityLinkRepo->linkOpportunity($emailRecordId, $recordId);
            return;
        }
        $column = match ($relationType) {
            'company' => 'company_id', 'partner' => 'partner_id', 'contact' => 'contact_id',
            'project', 'process' => 'project_id', 'contract' => 'contract_id',
            'ticket', 'subprocess' => 'ticket_id', 'task' => 'task_id', default => null,
        };
        if ($column !== null) {
            $this->associationRepo->updateRelationColumn($emailRecordId, $column, $recordId, $mailboxId, $userId);
            if (in_array($column, ['project_id', 'contract_id'], true)) {
                $this->opportunityLinkRepo->unlinkOpportunity($emailRecordId);
            }
        }
    }

    /** {@inheritdoc} */
    public function unlinkRelation(
        int $mailboxId, string $folder, string $uid, string $relationType,
        int $userId, ?PermissionContext $context = null,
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
        if ($emailRecordId === null) {
            return $this->buildEmptyResult();
        }

        $this->associationRepo->executeUnlink(
            $emailRecordId, $relationType === 'opportunity' ? 'process' : $relationType, $mailboxId, $userId
        );
        if (in_array($relationType, ['process', 'opportunity', 'all'], true)) {
            $this->opportunityLinkRepo->unlinkOpportunity($emailRecordId);
        }

        return $this->loadPersistedAssociations($emailRecordId, $effectiveContext, $mailboxId, $userId);
    }

    private function fetchMessageDetailOrNull(
        int $mailboxId, int $userId, string $folder, string $uid
    ): ?MailMessageDetailDto {
        try {
            return $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false, false);
        } catch (Exception $e) {
            error_log('[EmailContextAssociationService] getMessageDetail failed: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function loadPersistedAssociations(
        int $emailRecordId, PermissionContext $context, ?int $mailboxId = null, ?int $userId = null
    ): array {
        $row = $this->associationRepo->loadAssociationRow($emailRecordId, $mailboxId, $userId);
        if ($row === null) {
            return $this->buildEmptyResult();
        }
        $r = $this->crmResolver;
        $company = $this->fetchEntity(
            (int) ($row['company_id'] ?? 0), self::MOD_COMPANIES, $r->fetchCompanyRecord(...), $context
        );
        $partner = $this->fetchEntity(
            (int) ($row['partner_id'] ?? 0), self::MOD_PARTNERS, $r->fetchPartnerRecord(...), $context
        );
        $contact = $this->fetchEntity(
            (int) ($row['contact_id'] ?? 0), self::MOD_CONTACTS, $r->fetchContactRecord(...), $context
        );
        $subprocess = !empty($row['ticket_id'])
            ? $this->fetchEntity((int) $row['ticket_id'], self::MOD_TICKETS, $r->fetchTicketRecord(...), $context)
            : $this->fetchEntity((int) ($row['task_id'] ?? 0), self::MOD_TASKS, $r->fetchTaskRecord(...), $context);

        return $this->formatResult(
            $company, $partner, $contact, $this->resolvePersistedProcess($row, $emailRecordId, $context),
            $subprocess, $emailRecordId
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function resolvePersistedProcess(array $row, int $emailRecordId, PermissionContext $context): ?array
    {
        $r = $this->crmResolver;
        if (!empty($row['project_id'])) {
            return $this->fetchEntity(
                (int) $row['project_id'], self::MOD_PROJECTS, $r->fetchProjectRecord(...), $context
            );
        }
        if (!empty($row['contract_id'])) {
            return $this->fetchEntity(
                (int) $row['contract_id'], self::MOD_CONTRACTS, $r->fetchContractRecord(...), $context
            );
        }
        $oppId = $this->opportunityLinkRepo->findLinkedOpportunityId($emailRecordId);

        return $oppId !== null
            ? $this->fetchEntity($oppId, self::MOD_OPPORTUNITIES, $r->fetchOpportunityRecord(...), $context)
            : null;
    }

    /**
     * @param callable(int): ?array<string, mixed> $fetcher
     * @return array<string, mixed>|null
     */
    private function fetchEntity(int $id, string $module, callable $fetcher, PermissionContext $context): ?array
    {
        return ($id > 0 && $this->authorizer->canViewRelation($module, $context))
            ? $this->authorizer->filterScopedEntity($fetcher($id), $module, $context)
            : null;
    }

    /** @return array<string, mixed> */
    private function formatResult(
        ?array $company, ?array $partner, ?array $contact, ?array $process, ?array $subprocess, ?int $savedId
    ): array {
        $entities = [$company, $partner, $contact, $process, $subprocess];
        $count = count(array_filter($entities, static fn($v): bool => $v !== null));

        return [
            'company' => $company, 'partner' => $partner, 'contact' => $contact,
            'process' => $process, 'subprocess' => $subprocess, 'email_record_id' => $savedId,
            'associations_count' => $count, 'has_associations' => $count > 0,
        ];
    }

    /** @return array<string, mixed> */
    private function buildEmptyResult(): array
    {
        return $this->formatResult(null, null, null, null, null, null);
    }

    private function cleanEmail(string $email): string
    {
        return strtolower(trim(trim($email), '<>'));
    }

    /** @param array<mixed> $emails @return array<string> */
    private function cleanEmails(array $emails): array
    {
        return array_values(array_filter(array_map(fn(mixed $e): string => $this->cleanEmail((string) $e), $emails)));
    }
}
