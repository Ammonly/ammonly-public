<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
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
 * Enterprise Email Scanner & Metadata Matcher Service.
 *
 * Coordinates CRM prefix matching, customer/company linking, metadata-driven ownership resolution,
 * co-ownership deduplication, and workflow trigger dispatching during email ingestion.
 *
 * @package App\Modules\Mail\Application\Service
 */
final readonly class EmailScannerMatcherService implements EmailScannerMatcherServiceInterface
{
    private const string MODULE_EMAILS = 'emails';
    private const string STATUS_RECEIVED = 'received';

    private EmailEntityMatcher $entityMatcher;
    private EmailOwnershipResolver $ownershipResolver;
    private string $tablePrefix;

    /**
     * EmailScannerMatcherService constructor.
     *
     * @param PDO                             $pdo               Database connection handle.
     * @param RecordCoOwnerRepositoryInterface $coOwnerRepo       Relational co-owner repository.
     * @param EventDispatcherInterface        $dispatcher        PSR-14 event dispatcher.
     * @param string|null                     $tablePrefix       Database table prefix (resolves dynamically if null).
     * @param EmailEntityMatcher|null         $entityMatcher     Optional entity matcher helper.
     * @param EmailOwnershipResolver|null     $ownershipResolver Optional ownership resolver helper.
     * @param InboundCalendarReplyProcessor|null $calendarReplyProcessor Optional calendar reply processor.
     */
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
        $this->ownershipResolver = $ownershipResolver ?? new EmailOwnershipResolver(
            $this->pdo,
            $this->tablePrefix
        );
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
        $entities = $this->resolveEntities($subject, $detail->textBody, $fromEmail, $toEmails);

        $existingEmail = $this->findExistingEmailRecord($mailbox->id, $summary->messageId, $fromEmail, $subject);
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

        if ($this->calendarReplyProcessor !== null) {
            $icsList = [];
            foreach ($detail->attachments as $att) {
                $isIcs = str_ends_with(strtolower($att->filename), '.ics');
                if (($isIcs || str_contains($att->mimeType, 'calendar')) && $att->content !== null) {
                    $icsList[] = $att->content;
                }
            }
            $this->calendarReplyProcessor->processInboundReply($fromEmail, $subject, $icsList);
        }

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
     * Checks if email was already imported using RFC 822 Message-ID or composite hash.
     *
     * @return array{id: int, owner: int, co_owners: string|null}|null Existing record or null.
     */
    private function findExistingEmailRecord(
        int $mailboxId,
        ?string $messageId,
        string $fromEmail,
        string $subject
    ): ?array {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');

        if ($messageId !== null && trim($messageId) !== '') {
            $sql = "SELECT `id`, `owner`, `co_owners` FROM {$table} "
                . 'WHERE `message_id` = :mid AND `special_access` = 1 LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mid' => trim($messageId)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                return [
                    'id'        => (int) $row['id'],
                    'owner'     => (int) $row['owner'],
                    'co_owners' => isset($row['co_owners']) ? (string) $row['co_owners'] : null,
                ];
            }
        }

        $sqlFb = "SELECT `id`, `owner`, `co_owners` FROM {$table} "
            . 'WHERE `mailbox_id` = :mbid AND `from_email` = :from AND `subject` = :subj '
            . 'AND `special_access` = 1 LIMIT 1';
        $stmtFb = $this->pdo->prepare($sqlFb);
        $stmtFb->execute([
            ':mbid' => $mailboxId,
            ':from' => $fromEmail,
            ':subj' => $subject,
        ]);
        $rowFb = $stmtFb->fetch(PDO::FETCH_ASSOC);

        if ($rowFb !== false) {
            return [
                'id'        => (int) $rowFb['id'],
                'owner'     => (int) $rowFb['owner'],
                'co_owners' => isset($rowFb['co_owners']) ? (string) $rowFb['co_owners'] : null,
            ];
        }

        return null;
    }

    /**
     * Returns existing duplicate metadata without granting new co-owners from unverified Message-ID replays.
     *
     * @param array{id: int, owner: int, co_owners: string|null} $existing Existing record info.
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
            ? date('Y-m-d H:i:s', strtotime($summary->date))
            : date('Y-m-d H:i:s');

        $hasAttachments = count($detail->attachments) > 0 ? 1 : 0;
        $coOwnersJson = !empty($ownership['co_owners']) ? json_encode($ownership['co_owners']) : null;

        $sql = "INSERT INTO {$table} (
            `mailbox_id`, `direction`, `email_status`, `subject`, `from_email`, `from_name`,
            `to_email`, `reply_to`, `body_html`, `body_text`, `message_id`, `received_at`,
            `has_attachments`, `special_access`, `owner`, `created_by`, `co_owners`,
            `ticket_id`, `contact_id`, `company_id`
        ) VALUES (
            :mailbox_id, :direction, :email_status, :subject, :from_email, :from_name,
            :to_email, :reply_to, :body_html, :body_text, :message_id, :received_at,
            :has_attachments, 1, :owner, :created_by, :co_owners,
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
            ':co_owners'       => $coOwnersJson,
            ':ticket_id'       => $entities['ticket_id'],
            ':contact_id'      => $entities['contact_id'],
            ':company_id'      => $entities['company_id'],
        ]);

        return (int) $this->pdo->lastInsertId();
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
            'message_id'      => $detail->summary->messageId,
            'ticket_id'       => $entities['ticket_id'],
            'contact_id'      => $entities['contact_id'],
            'company_id'      => $entities['company_id'],
            'owner'           => $ownership['owner'],
            'co_owners'       => $ownership['co_owners'],
            'has_attachments' => count($detail->attachments) > 0 ? 1 : 0,
        ];

        $event = new RecordCreatedEvent(self::MODULE_EMAILS, $emailId, $payload, $context);
        $this->dispatcher->dispatch($event);
    }
}
