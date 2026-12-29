<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Webmail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Webmail\Infrastructure\Repository\SqlEmailSmartRecordRepository;
use InvalidArgumentException;
use PDO;

/**
 * Extracts structured entity data from an email message in the active tier (`{prefix}mod_emails_records`)
 * and creates business records driven declaratively by `#1019 data_mapping` and `#34 system_prefixes`,
 * enforcing CBAC record/mailbox ownership and whitelisting user overrides.
 */
final readonly class EmailSmartRecordExtractorService
{
    private ?PermissionGuard $permissionGuard;
    private PrefixGeneratorService $prefixGenerator;
    private string $tierPrefix;
    private SqlEmailSmartRecordRepository $repository;
    private EmailSmartEntityCreator $entityCreator;

    public function __construct(
        private PDO $pdo,
        ?PermissionGuard $permissionGuard = null,
        ?PrefixGeneratorService $prefixGenerator = null,
        ?string $tierPrefix = null,
        ?SqlEmailSmartRecordRepository $repository = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->prefixGenerator = $prefixGenerator
            ?? new PrefixGeneratorService(new SqlPrefixRepository($this->pdo));
        $this->tierPrefix = $tierPrefix ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolvePrefix();
        $this->repository = $repository ?? new SqlEmailSmartRecordRepository($this->pdo, $this->tierPrefix);
        $this->entityCreator = new EmailSmartEntityCreator($this->pdo, $this->tierPrefix, $this->repository);
    }

    /**
     * Returns all target modules configured for `emails -> *` transitions in `#1019` with `#34` sample numbers.
     *
     * @return array<string, array{module: string, label: string, sample_number: string, module_id: int}>
     */
    public function getSupportedTargetModules(): array
    {
        $transitions = SqlConversionMappingRepository::findTransitionsFromSource(
            'emails',
            $this->pdo,
            $this->tierPrefix
        );
        $supported = [];
        foreach ($transitions as $targetModule => $spec) {
            $supported[$targetModule] = [
                'module'        => $targetModule,
                'label'         => (string) ($spec['targetLabel'] ?? ucfirst(str_replace('_', ' ', $targetModule))),
                'sample_number' => SqlNumberingPrefixRepository::formatSampleNumber(
                    $targetModule,
                    $this->pdo,
                    $this->tierPrefix
                ),
                'module_id'     => (int) ($spec['targetModuleId'] ?? 0),
            ];
        }

        return $supported;
    }

    /**
     * Extracts candidate fields from an email record after verifying read access and mailbox/owner scope.
     *
     * @return array<string, mixed>
     */
    public function extractCandidateData(int $emailId, ?PermissionContext $context = null): array
    {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Authentication and permission guard are required.');
        }

        $email = $this->repository->fetchEmailRow($emailId);
        if ($email === null) {
            return [];
        }
        $this->assertEmailAccess($email, $context, 'read');

        $fromEmail = strtolower(trim((string) ($email['from_email'] ?? '')));
        $fromName = trim((string) ($email['from_name'] ?? ''));
        $rawSubject = trim((string) ($email['subject'] ?? ''));
        $cleanSubject = trim((string) preg_replace('/^(?:re|fw|fwd|odp|pd):\s*/i', '', $rawSubject));
        $bodyText = !empty($email['body_text'])
            ? trim((string) $email['body_text'])
            : trim(strip_tags((string) ($email['body_html'] ?? '')));

        [$firstName, $lastName] = $this->splitPersonName($fromName, $fromEmail);
        $domain = str_contains($fromEmail, '@') ? substr($fromEmail, strpos($fromEmail, '@') + 1) : '';
        $matchedContact = $this->resolveAuthorizedContact($fromEmail, $context);
        $candidateCompanyId = (int) ($matchedContact['company_id'] ?? $email['company_id'] ?? 0);
        if ($candidateCompanyId <= 0 && $domain !== '') {
            $candidateCompanyId = $this->repository->findCompanyIdByDomain($domain);
        }
        $matchedCompanyId = $this->resolveAuthorizedCompanyId($candidateCompanyId, $context);
        $contractId = $matchedCompanyId !== null
            ? $this->resolveAuthorizedContractId($matchedCompanyId, $context)
            : null;

        return [
            'email_id'     => $emailId,
            'subject'      => $cleanSubject !== '' ? $cleanSubject : 'Message #' . $emailId,
            'description'  => $bodyText,
            'from_email'   => $fromEmail,
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'phone'        => $this->extractPhoneFromBody($bodyText),
            'company_name' => $domain !== '' ? ucfirst((string) strtok($domain, '.')) : $lastName,
            'company_id'   => $matchedCompanyId,
            'contact_id'   => isset($matchedContact['id']) ? (int) $matchedContact['id'] : null,
            'contract_id'  => $contractId,
            'priority'     => $this->detectPriority($cleanSubject . ' ' . $bodyText),
        ];
    }

    /**
     * Creates a record in the target module from an email and links the email to the created record.
     *
     * @param array<string, mixed> $overrides
     * @return array{module: string, record_id: int, record_no: string|null}
     */
    public function createRecordFromEmail(
        string $targetModule,
        int $emailId,
        array $overrides,
        PermissionContext $context,
    ): array {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Authentication and permission guard are required.');
        }
        $spec = SqlConversionMappingRepository::findTransition('emails', $targetModule, $this->pdo, $this->tierPrefix);
        if ($spec === null) {
            throw new InvalidArgumentException('Unsupported target module for smart email creation.');
        }
        $actionCode = (string) ($spec['actionCode'] ?? 'webmail_create_record');
        $canCreate = $this->permissionGuard->canView($context, 'emails')
            && $this->permissionGuard->canAction($context, 'create', $targetModule)
            && $this->permissionGuard->canAction($context, $actionCode, $targetModule);
        if (!$canCreate) {
            throw new PermissionDeniedException('You do not have permission to create records from Webmail.');
        }

        $email = $this->repository->fetchEmailRow($emailId);
        if ($email === null) {
            throw new InvalidArgumentException('Source email record not found.');
        }
        $this->assertEmailAccess($email, $context, 'read');
        $this->assertEmailAccess($email, $context, 'edit');

        $allowedFields = SqlConversionMappingRepository::getEmailAllowedOverrideFields();
        $safeOverrides = array_intersect_key($overrides, array_flip($allowedFields));
        $extracted = array_merge($this->extractCandidateData($emailId, $context), $safeOverrides);
        $moduleId = (int) ($spec['targetModuleId'] ?? 0);
        $prefixField = (string) ($spec['mappingRules']['prefix_field'] ?? 'id');
        $recordNo = $moduleId > 0 ? $this->prefixGenerator->generateNextValue($moduleId, $prefixField) : null;
        if ($recordNo === null || $recordNo === '') {
            $recordNo = SqlNumberingPrefixRepository::allocateNextNumberForModule(
                $targetModule,
                $this->pdo,
                $this->tierPrefix,
                $this->repository->moduleTable($targetModule)
            );
        }
        $resolvedOwner = SqlNumberingPrefixRepository::resolveFallbackOwnerId(
            $this->pdo,
            $this->tierPrefix,
            $context->actorUserId
        );
        $actorId = max(1, $resolvedOwner);

        $recordId = $this->entityCreator->createEntity($targetModule, $extracted, $recordNo, $actorId, $spec);
        $this->entityCreator->linkEmailToCreatedEntity($emailId, $targetModule, $recordId, $extracted, $spec);

        return ['module' => $targetModule, 'record_id' => $recordId, 'record_no' => $recordNo];
    }

    /** @param array<string, mixed> $email */
    private function assertEmailAccess(array $email, PermissionContext $context, string $operation): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Authentication is required to access email records.');
        }
        if (!$this->permissionGuard->canView($context, 'emails')) {
            throw new PermissionDeniedException('You do not have permission to view email records.');
        }

        $subject = $email + ['module_name' => 'emails'];
        if (!$this->permissionGuard->canRecord($context, $subject, $operation)) {
            throw new PermissionDeniedException('You do not have permission to access this email record.');
        }

        $hasOwner = isset($email['owner']) && (int) $email['owner'] > 0;
        $hasMailbox = isset($email['mailbox_id']) && (int) $email['mailbox_id'] > 0;
        $isPermitted = $this->permissionGuard->canAction($context, 'view_all_mailboxes', 'emails')
            || ($hasOwner && $this->permissionGuard->isRecordOwner($context, $email))
            || ($hasMailbox && $this->repository->userOwnsMailbox($context->actorUserId, (int) $email['mailbox_id']));

        if (!$isPermitted) {
            throw new PermissionDeniedException('You do not own the mailbox associated with this email.');
        }
    }

    /** @return array<string, mixed>|null */
    private function resolveAuthorizedContact(string $fromEmail, PermissionContext $context): ?array
    {
        if (
            $fromEmail === ''
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, 'contacts')
        ) {
            return null;
        }
        $contact = $this->repository->findContactByEmail($fromEmail);
        if ($contact === null) {
            return null;
        }
        $subject = $contact + ['module' => 'contacts', 'module_name' => 'contacts'];

        return $this->permissionGuard->canRecord($context, $subject, 'read') ? $contact : null;
    }

    private function resolveAuthorizedCompanyId(int $companyId, PermissionContext $context): ?int
    {
        if (
            $companyId <= 0
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, 'companies')
        ) {
            return null;
        }
        $row = $this->repository->fetchRecordForAccessCheck('companies', $companyId);
        if ($row === null) {
            return null;
        }
        $subject = $row + ['module' => 'companies', 'module_name' => 'companies'];

        return $this->permissionGuard->canRecord($context, $subject, 'read') ? $companyId : null;
    }

    private function resolveAuthorizedContractId(int $companyId, PermissionContext $context): ?int
    {
        if (
            $companyId <= 0
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, 'contracts')
        ) {
            return null;
        }
        $contractId = $this->repository->findActiveContractId($companyId);
        $row = $contractId !== null ? $this->repository->fetchRecordForAccessCheck('contracts', $contractId) : null;
        if ($contractId === null || $row === null) {
            return null;
        }
        $subject = $row + ['module' => 'contracts', 'module_name' => 'contracts'];

        return $this->permissionGuard->canRecord($context, $subject, 'read') ? $contractId : null;
    }

    /** @return array{0: string, 1: string} */
    private function splitPersonName(string $fromName, string $fromEmail): array
    {
        $clean = trim($fromName, " \t\n\r\0\x0B\"'");
        if ($clean === '' && str_contains($fromEmail, '@')) {
            $clean = ucwords(str_replace(['.', '_', '-'], ' ', (string) strtok($fromEmail, '@')));
        }
        $parts = preg_split('/\s+/', $clean) ?: [];
        $first = $parts[0] ?? 'Contact';
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'Customer';

        return [$first, $last];
    }

    private function extractPhoneFromBody(string $body): string
    {
        return preg_match('/(?:\+?\d{2}[\s-]?)?(?:\d{3}[\s-]?){3}/', $body, $m) ? trim($m[0]) : '';
    }

    private function detectPriority(string $text): string
    {
        $lower = mb_strtolower($text);
        $rules = SqlConversionMappingRepository::getEmailPriorityKeywords($this->pdo, $this->tierPrefix);
        $defaultPriority = isset($rules['default']) && is_string($rules['default']) ? $rules['default'] : 'p3_medium';

        foreach ($rules as $priorityCode => $keywords) {
            if ($priorityCode === 'default' || !is_array($keywords)) {
                continue;
            }
            foreach ($keywords as $keyword) {
                if (is_string($keyword) && $keyword !== '' && str_contains($lower, mb_strtolower($keyword))) {
                    return (string) $priorityCode;
                }
            }
        }

        return $defaultPriority;
    }
}
