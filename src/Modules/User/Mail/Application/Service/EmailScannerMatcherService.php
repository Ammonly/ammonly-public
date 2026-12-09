<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Calendar\Application\Service\InboundCalendarReplyProcessor;
use App\Modules\Mail\Application\Contract\EmailScannerMatcherServiceInterface;
use App\Modules\Mail\Application\Service\Scanner\EmailEntityMatcher;
use App\Modules\Mail\Application\Service\Scanner\EmailOwnershipResolver;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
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
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EventDispatcherInterface $dispatcher,
        ?string $tablePrefix = null,
        ?EmailEntityMatcher $entityMatcher = null,
        ?EmailOwnershipResolver $ownershipResolver = null,
        private ?InboundCalendarReplyProcessor $calendarReplyProcessor = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->entityMatcher = $entityMatcher ?? new EmailEntityMatcher($this->pdo, $this->tablePrefix);
        $this->ownershipResolver = $ownershipResolver ?? new EmailOwnershipResolver($this->pdo, $this->tablePrefix);
    }

    /**
     * {@inheritdoc}
     */
    public function resolveEntities(
        string $subject,
        string $bodyText,
        string $fromEmail,
        array $toEmails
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
        int $defaultOwner
    ): array {
        return $this->ownershipResolver->resolveOwnership($fromEmail, $toEmails, $ccEmails, $bccEmails, $defaultOwner);
    }

    /**
     * {@inheritdoc}
     */
    public function processIngestion(
        UserMailbox $mailbox,
        MailMessageDetailDto $detail,
        bool $dryRun = false
    ): array {
        $summary = $detail->summary;
        $subject = trim($summary->subject) !== '' ? $summary->subject : '(No Subject)';
        $fromEmail = $this->ownershipResolver->cleanEmail($summary->fromEmail);
        $fromName = trim($summary->fromName) !== '' ? $summary->fromName : $fromEmail;
        $toEmails = $summary->to;
        $ccEmails = $summary->cc;
        $bccEmails = $this->ownershipResolver->resolveAllBccAddresses($detail);

        $primaryTo = !empty($toEmails)
            ? $this->ownershipResolver->cleanEmail((string) $toEmails[0])
            : $mailbox->email;
        $replyTo = !empty($detail->replyTo)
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
        $entities = $this->resolveEntities($subject, $detail->textBody, $fromEmail, $toEmails);
        $candidateTicketId = $entities['ticket_id'];
        $ticketTrust = ['allowed' => false, 'sender_matches_party' => false, 'auth_ok' => true, 'policy' => 'default'];
        if ($candidateTicketId !== null) {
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
        }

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

        if (!empty($ownership['co_owners'])) {
            $this->coOwnerRepo->syncCoOwners(self::MODULE_EMAILS, $emailId, $ownership['co_owners']);
        }

        $this->notifyCalendarReplyProcessor($fromEmail, $subject, $detail);

        $entities['candidate_ticket_id'] = $candidateTicketId;
        $entities['sender_matches_ticket_party'] = $ticketTrust['sender_matches_party'];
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
     * Checks if email was already imported using RFC 822 Message-ID or bounded content hash when Message-ID is absent.
     *
     * @return array{id: int, owner: int}|null Existing record or null.
     */
    private function findExistingEmailRecord(
        int $mailboxId,
        ?string $messageId,
        string $fromEmail,
        string $subject,
        string $bodyText = '',
    ): ?array {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
        $cleanMessageId = $messageId !== null ? trim($messageId) : '';
        if ($cleanMessageId !== '') {
            $sql = "SELECT `id`, `owner` FROM {$table} "
                . 'WHERE `mailbox_id` = :mbid AND `message_id` = :mid AND `special_access` = 1 LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mbid' => $mailboxId, ':mid' => $cleanMessageId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? ['id' => (int) $row['id'], 'owner' => (int) $row['owner']] : null;
        }

        return $this->findMissingMessageIdDuplicate($table, $mailboxId, $fromEmail, $subject, $bodyText);
    }

    /** @return array{id: int, owner: int}|null */
    private function findMissingMessageIdDuplicate(
        string $quotedTable,
        int $mailboxId,
        string $fromEmail,
        string $subject,
        string $bodyText,
    ): ?array {
        $windowMin = RuntimeSettingResolver::getInt(
            'mail.inbound_missing_msgid_dedup_window_minutes',
            $this->pdo,
            $this->tablePrefix,
            1440
        );
        $cutoff = date(self::SQL_DATETIME_FORMAT, time() - ($windowMin * 60));
        $sqlFb = "SELECT `id`, `owner`, `body_text` FROM {$quotedTable} "
            . 'WHERE `mailbox_id` = :mbid AND `from_email` = :from AND `subject` = :subj '
            . "AND (`message_id` IS NULL OR `message_id` = '') AND `received_at` >= :cutoff "
            . 'AND `special_access` = 1 ORDER BY `id` DESC LIMIT 5';
        $stmtFb = $this->pdo->prepare($sqlFb);
        $stmtFb->execute([':mbid' => $mailboxId, ':from' => $fromEmail, ':subj' => $subject, ':cutoff' => $cutoff]);
        $expectedHash = hash('sha256', trim($bodyText));
        while ($rowFb = $stmtFb->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($rowFb) && hash('sha256', trim((string) ($rowFb['body_text'] ?? ''))) === $expectedHash) {
                return ['id' => (int) $rowFb['id'], 'owner' => (int) $rowFb['owner']];
            }
        }

        return null;
    }

    /**
     * Returns existing duplicate metadata without granting new co-owners from unverified Message-ID replays.
     *
     * @param array{id: int, owner: int} $existing Existing record info.
     * @return array{status: string, email_id: int, owner: int, co_owners: array<int>, is_duplicate: bool}
     */
    private function handleExistingDuplicate(array $existing): array
    {
        $emailId = $existing['id'];
        $currentCoOwners = $this->coOwnerRepo->findCoOwnerIds(self::MODULE_EMAILS, $emailId);

        return [
            'status'       => 'duplicate_merged',
            'email_id'     => $emailId,
            'owner'        => $existing['owner'],
            'co_owners'    => $currentCoOwners,
            'is_duplicate' => true,
        ];
    }

    /**
     * Persists fresh email row into mod_emails_records.
     */
    private function insertEmailRecord(
        UserMailbox $mailbox,
        MailMessageDetailDto $detail,
        array $ownership,
        array $entities,
        string $primaryTo,
        ?string $replyTo,
        string $fromName
    ): int {
        $table = $this->tablePrefix . 'mod_emails_records';
        $summary = $detail->summary;

        $bodyText = $detail->textBody;
        $bodyHtml = $detail->htmlBody !== ''
            ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitizeEmail($detail->htmlBody, false)['html']
            : nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));

        $receivedAt = $summary->date !== '' && strtotime($summary->date) !== false
            ? date(self::SQL_DATETIME_FORMAT, strtotime($summary->date))
            : date(self::SQL_DATETIME_FORMAT);

        $hasAttachments = count($detail->attachments) > 0 ? 1 : 0;

        $sql = "INSERT INTO {$table} (
            `mailbox_id`, `direction`, `email_status`, `subject`, `from_email`, `from_name`,
            `to_email`, `reply_to`, `body_html`, `body_text`, `message_id`, `received_at`,
            `has_attachments`, `special_access`, `owner`, `created_by`,
            `ticket_id`, `contact_id`, `company_id`
        ) VALUES (
            :mailbox_id, :direction, :email_status, :subject, :from_email, :from_name,
            :to_email, :reply_to, :body_html, :body_text, :message_id, :received_at,
            :has_attachments, 1, :owner, :created_by,
            :ticket_id, :contact_id, :company_id
        )";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':mailbox_id'      => $mailbox->id,
            ':direction'       => $ownership['direction'],
            ':email_status'    => self::STATUS_RECEIVED,
            ':subject'         => trim($summary->subject) !== '' ? $summary->subject : '(No Subject)',
            ':from_email'      => $this->ownershipResolver->cleanEmail($summary->fromEmail),
            ':from_name'       => $fromName,
            ':to_email'        => $primaryTo,
            ':reply_to'        => $replyTo,
            ':body_html'       => $bodyHtml,
            ':body_text'       => $bodyText,
            ':message_id'      => $summary->messageId,
            ':received_at'     => $receivedAt,
            ':has_attachments' => $hasAttachments,
            ':owner'           => $ownership['owner'],
            ':created_by'      => $ownership['created_by'],
            ':ticket_id'       => $entities['ticket_id'],
            ':contact_id'      => $entities['contact_id'],
            ':company_id'      => $entities['company_id'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function notifyCalendarReplyProcessor(
        string $fromEmail,
        string $subject,
        MailMessageDetailDto $detail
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
     * Dispatches RecordCreatedEvent to invoke DAG workflows.
     */
    private function dispatchCreatedEvent(
        UserMailbox $mailbox,
        int $emailId,
        MailMessageDetailDto $detail,
        array $ownership,
        array $entities,
        string $primaryTo
    ): void {
        // Dedicated non-impersonating system scanner context (never impersonates spoofed From: owner).
        $context = new PermissionContext(0, '127.0.0.1', false, false);
        $sanitizedHtml = $detail->htmlBody !== ''
            ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitizeEmail($detail->htmlBody, false)['html']
            : '';

        $payload = [
            'id'              => $emailId,
            'mailbox_id'      => $mailbox->id,
            'direction'       => $ownership['direction'],
            'email_status'    => self::STATUS_RECEIVED,
            'subject'         => $detail->summary->subject,
            'from_email'      => $detail->summary->fromEmail,
            'from_name'       => $detail->summary->fromName,
            'to_email'        => $primaryTo,
            'body_text'       => $detail->textBody,
            'body_html'       => $sanitizedHtml,
            'message_id'                  => $detail->summary->messageId,
            'ticket_id'                   => $entities['ticket_id'],
            'candidate_ticket_id'         => $entities['candidate_ticket_id'] ?? $entities['ticket_id'],
            'sender_matches_ticket_party' => !empty($entities['sender_matches_ticket_party']) ? 1 : 0,
            'spf_status'                  => $detail->spfStatus,
            'dkim_status'                 => $detail->dkimStatus,
            'dmarc_status'                => $detail->dmarcStatus,
            'contact_id'                  => $entities['contact_id'],
            'company_id'                  => $entities['company_id'],
            'owner'           => $ownership['owner'],
            'co_owners'       => $ownership['co_owners'],
            'has_attachments' => count($detail->attachments) > 0 ? 1 : 0,
        ];

        $event = new RecordCreatedEvent(self::MODULE_EMAILS, $emailId, $payload, $context);
        $this->dispatcher->dispatch($event);
    }
}
