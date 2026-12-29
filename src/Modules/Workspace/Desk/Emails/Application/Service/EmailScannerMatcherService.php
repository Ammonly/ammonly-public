<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Calendar\Application\Service\InboundCalendarReplyProcessor;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailScannerMatcherServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Scanner\EmailEntityMatcher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Scanner\EmailOwnershipResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailScannerMatchRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailScannerMatchRepository;
use PDO;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Coordinates CRM prefix matching, customer/company linking, ownership resolution, and workflow triggers.
 */
final readonly class EmailScannerMatcherService implements EmailScannerMatcherServiceInterface
{
    private const string MODULE_EMAILS = 'emails';
    private const string STATUS_RECEIVED = 'received';
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private EmailEntityMatcher $entityMatcher;
    private EmailOwnershipResolver $ownershipResolver;
    private EmailScannerMatchRepositoryInterface $matchRepo;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EventDispatcherInterface $dispatcher,
        ?string $tablePrefix = null,
        ?EmailEntityMatcher $entityMatcher = null,
        ?EmailOwnershipResolver $ownershipResolver = null,
        private ?InboundCalendarReplyProcessor $calendarReplyProcessor = null,
        ?EmailScannerMatchRepositoryInterface $matchRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->matchRepo = $matchRepo ?? new SqlEmailScannerMatchRepository($this->pdo, $this->tablePrefix);
        $this->entityMatcher = $entityMatcher ?? new EmailEntityMatcher($this->pdo, $this->tablePrefix);
        $this->ownershipResolver = $ownershipResolver
            ?? new EmailOwnershipResolver($this->pdo, $this->tablePrefix, $this->matchRepo);
    }

    /**
     * {@inheritdoc}
     */
    public function resolveEntities(
        string $subject,
        string $bodyText,
        string $fromEmail,
        array $toEmails,
    ): array {
        return $this->entityMatcher->resolveEntities($subject, $bodyText, $fromEmail, $toEmails);
    }

    /**
     * {@inheritdoc}
     */
    public function resolveOwnership(
        string $fromEmail,
        array $toEmails,
        array $ccEmails,
        array $bccEmails,
        int $defaultOwner,
    ): array {
        return $this->ownershipResolver->resolveOwnership($fromEmail, $toEmails, $ccEmails, $bccEmails, $defaultOwner);
    }

    /**
     * {@inheritdoc}
     */
    public function processIngestion(
        UserMailbox $mailbox,
        MailMessageDetailDto $detail,
        bool $dryRun = false,
    ): array {
        $summary = $detail->summary;
        $subject = trim($summary->subject) !== '' ? $summary->subject : '(No Subject)';
        $fromEmail = $this->ownershipResolver->cleanEmail($summary->fromEmail);
        $fromName = trim($summary->fromName) !== '' ? $summary->fromName : $fromEmail;
        $toEmails = $summary->to;
        $ccEmails = $summary->cc;
        $bccEmails = $this->ownershipResolver->resolveAllBccAddresses($detail);

        $primaryTo = $toEmails !== []
            ? $this->ownershipResolver->cleanEmail((string) $toEmails[0])
            : $mailbox->email;
        $replyTo = $detail->replyTo !== []
            ? $this->ownershipResolver->cleanEmail((string) $detail->replyTo[0])
            : null;

        $ownership = $this->resolveOwnership($fromEmail, $toEmails, $ccEmails, $bccEmails, $mailbox->owner);
        if ($ownership['direction'] === EmailOwnershipResolver::DIRECTION_INBOUND) {
            $ownership['co_owners'] = $this->ownershipResolver->filterInboundRecipientCoOwners(
                $ownership['co_owners'],
                [...$toEmails, ...$ccEmails, ...$bccEmails],
                $mailbox->owner
            );
        }

        [$entities, $candidateTicketId, $senderMatchesParty] = $this->resolveVerifiedEntities(
            $subject,
            $detail,
            $fromEmail,
            $toEmails
        );

        $existingEmail = $this->findExistingEmailRecord(
            $mailbox->id,
            $summary->messageId,
            $fromEmail,
            $subject,
            $detail->textBody
        );
        if ($existingEmail !== null) {
            return $this->handleExistingDuplicate($existingEmail);
        }

        if ($dryRun) {
            return [
                'status'       => 'dry_run',
                'email_id'     => null,
                'owner'        => $ownership['owner'],
                'co_owners'    => $ownership['co_owners'],
                'is_duplicate' => false,
            ];
        }

        $emailId = $this->insertEmailRecord(
            $mailbox,
            $detail,
            $ownership,
            $entities,
            $primaryTo,
            $replyTo,
            $fromName
        );
        if ($ownership['co_owners'] !== []) {
            $this->coOwnerRepo->syncCoOwners(self::MODULE_EMAILS, $emailId, $ownership['co_owners']);
        }
        $this->notifyCalendarReplyProcessor($fromEmail, $subject, $detail);

        $entities['candidate_ticket_id'] = $candidateTicketId;
        $entities['sender_matches_ticket_party'] = $senderMatchesParty;
        $this->dispatchCreatedEvent($mailbox, $emailId, $detail, $ownership, $entities, $primaryTo);

        return [
            'status'       => 'imported',
            'email_id'     => $emailId,
            'owner'        => $ownership['owner'],
            'co_owners'    => $ownership['co_owners'],
            'is_duplicate' => false,
        ];
    }

    /**
     * @param array<string> $toEmails
     * @return array{0: array<string, mixed>, 1: ?int, 2: bool}
     */
    private function resolveVerifiedEntities(
        string $subject,
        MailMessageDetailDto $detail,
        string $fromEmail,
        array $toEmails,
    ): array {
        $entities = $this->resolveEntities($subject, $detail->textBody, $fromEmail, $toEmails);
        $candidateTicketId = $entities['ticket_id'];
        if ($candidateTicketId === null) {
            return [$entities, null, false];
        }

        $ticketTrust = $this->entityMatcher->evaluateInboundTicketBinding(
            $candidateTicketId,
            $fromEmail,
            $detail->spfStatus,
            $detail->dkimStatus,
            $detail->dmarcStatus
        );
        if (!$ticketTrust['allowed']) {
            $entities['ticket_id'] = null;
            $senderContact = $this->entityMatcher->lookupContactByEmailAddresses([$fromEmail]);
            $entities['contact_id'] = $senderContact['id'] ?? null;
            $entities['company_id'] = $senderContact['company_id']
                ?? $this->entityMatcher->lookupCompanyByEmailAddresses([$fromEmail]);
        }

        return [$entities, $candidateTicketId, $ticketTrust['sender_matches_party']];
    }

    /**
     * @return array{id: int, owner: int}|null
     */
    private function findExistingEmailRecord(
        int $mailboxId,
        ?string $messageId,
        string $fromEmail,
        string $subject,
        string $bodyText = '',
    ): ?array {
        $cleanMessageId = $messageId !== null ? trim($messageId) : '';
        $windowMin = $cleanMessageId === ''
            ? RuntimeSettingResolver::getInt(
                'mail.inbound_missing_msgid_dedup_window_minutes',
                $this->pdo,
                $this->tablePrefix,
                1440
            )
            : 1440;

        return $this->matchRepo->findExistingImportedEmail(
            $mailboxId,
            $cleanMessageId,
            $fromEmail,
            $subject,
            $bodyText,
            $windowMin
        );
    }

    /**
     * @param array{id: int, owner: int} $existing
     * @return array{status: string, email_id: int, owner: int, co_owners: array<int>, is_duplicate: bool}
     */
    private function handleExistingDuplicate(array $existing): array
    {
        $emailId = $existing['id'];

        return [
            'status'       => 'duplicate_merged',
            'email_id'     => $emailId,
            'owner'        => $existing['owner'],
            'co_owners'    => $this->coOwnerRepo->findCoOwnerIds(self::MODULE_EMAILS, $emailId),
            'is_duplicate' => true,
        ];
    }

    /**
     * @param array<string, mixed> $ownership
     * @param array<string, mixed> $entities
     */
    private function insertEmailRecord(
        UserMailbox $mailbox,
        MailMessageDetailDto $detail,
        array $ownership,
        array $entities,
        string $primaryTo,
        ?string $replyTo,
        string $fromName,
    ): int {
        $summary = $detail->summary;
        $bodyText = $detail->textBody;
        $bodyHtml = $detail->htmlBody !== ''
            ? HtmlSanitizerService::sanitizeEmail($detail->htmlBody, false)['html']
            : nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
        $parsedTs = $summary->date !== '' ? strtotime($summary->date) : false;
        $receivedAt = $parsedTs !== false
            ? date(self::SQL_DATETIME_FORMAT, $parsedTs)
            : date(self::SQL_DATETIME_FORMAT);

        return $this->matchRepo->insertImportedEmail([
            'mailbox_id'      => $mailbox->id,
            'direction'       => $ownership['direction'],
            'email_status'    => self::STATUS_RECEIVED,
            'subject'         => trim($summary->subject) !== '' ? $summary->subject : '(No Subject)',
            'from_email'      => $this->ownershipResolver->cleanEmail($summary->fromEmail),
            'from_name'       => $fromName,
            'to_email'        => $primaryTo,
            'reply_to'        => $replyTo,
            'body_html'       => $bodyHtml,
            'body_text'       => $bodyText,
            'message_id'      => $summary->messageId,
            'received_at'     => $receivedAt,
            'has_attachments' => $detail->attachments !== [] ? 1 : 0,
            'owner'           => $ownership['owner'],
            'created_by'      => $ownership['created_by'],
            'ticket_id'       => $entities['ticket_id'],
            'contact_id'      => $entities['contact_id'],
            'company_id'      => $entities['company_id'],
        ]);
    }

    private function notifyCalendarReplyProcessor(
        string $fromEmail,
        string $subject,
        MailMessageDetailDto $detail,
    ): void {
        if ($this->calendarReplyProcessor === null) {
            return;
        }
        $icsList = [];
        foreach ($detail->attachments as $att) {
            $isIcs = str_ends_with(strtolower($att->filename), '.ics');
            if (($isIcs || str_contains($att->mimeType, 'calendar')) && $att->content !== null) {
                $icsList[] = $att->content;
            }
        }
        $this->calendarReplyProcessor->processInboundReply(
            $fromEmail,
            $subject,
            $icsList,
            $detail->spfStatus,
            $detail->dkimStatus,
            $detail->dmarcStatus
        );
    }

    /**
     * @param array<string, mixed> $ownership
     * @param array<string, mixed> $entities
     */
    private function dispatchCreatedEvent(
        UserMailbox $mailbox,
        int $emailId,
        MailMessageDetailDto $detail,
        array $ownership,
        array $entities,
        string $primaryTo,
    ): void {
        $context = new PermissionContext(0, '127.0.0.1', false, false);
        $sanitizedHtml = $detail->htmlBody !== ''
            ? HtmlSanitizerService::sanitizeEmail($detail->htmlBody, false)['html']
            : '';

        $payload = [
            'id'                          => $emailId,
            'mailbox_id'                  => $mailbox->id,
            'direction'                   => $ownership['direction'],
            'email_status'                => self::STATUS_RECEIVED,
            'subject'                     => $detail->summary->subject,
            'from_email'                  => $detail->summary->fromEmail,
            'from_name'                   => $detail->summary->fromName,
            'to_email'                    => $primaryTo,
            'body_text'                   => $detail->textBody,
            'body_html'                   => $sanitizedHtml,
            'message_id'                  => $detail->summary->messageId,
            'ticket_id'                   => $entities['ticket_id'],
            'candidate_ticket_id'         => $entities['candidate_ticket_id'] ?? $entities['ticket_id'],
            'sender_matches_ticket_party' => !empty($entities['sender_matches_ticket_party']) ? 1 : 0,
            'spf_status'                  => $detail->spfStatus,
            'dkim_status'                 => $detail->dkimStatus,
            'dmarc_status'                => $detail->dmarcStatus,
            'contact_id'                  => $entities['contact_id'],
            'company_id'                  => $entities['company_id'],
            'owner'                       => $ownership['owner'],
            'co_owners'                   => $ownership['co_owners'],
            'has_attachments'             => $detail->attachments !== [] ? 1 : 0,
        ];

        $this->dispatcher->dispatch(new RecordCreatedEvent(self::MODULE_EMAILS, $emailId, $payload, $context));
    }
}
