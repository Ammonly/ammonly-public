<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Splits a linked email message or comment from an existing ticket into a new child ticket
 * (`parent_id = $sourceTicketId`), copying company, contract, category, priority, and requester contacts.
 *
 * @package App\Modules\Workspace\Support\Tickets\Application\Service
 */
final readonly class TicketSplitApplicationService
{
    private const string IDENTIFIER_PATTERN = '/^\w+$/';

    private ?PermissionGuard $permissionGuard;
    private TicketSplitPersistenceHelper $persistence;

    public function __construct(
        private PDO $pdo,
        ?PermissionGuard $permissionGuard = null,
        ?PrefixGeneratorService $prefixGenerator = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $generator = $prefixGenerator ?? new PrefixGeneratorService(new SqlPrefixRepository($this->pdo));
        $this->persistence = new TicketSplitPersistenceHelper($this->pdo, $generator);
    }

    /**
     * Builds initial pre-filled preview values for the Ticket Split modal.
     *
     * @return array<string, mixed>
     */
    public function buildSplitPreview(
        string $tableName,
        int $sourceTicketId,
        int $emailId = 0,
        int $commentId = 0,
        ?PermissionContext $context = null,
        string $moduleName = 'tickets',
    ): array {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Authentication and permission guard are required.');
        }
        $this->assertTableMatchesActorTier($tableName, $context);
        if ($sourceTicketId <= 0) {
            return [];
        }

        if (!$this->permissionGuard->canView($context, $moduleName, $moduleName)) {
            throw new PermissionDeniedException('You do not have permission to view tickets.');
        }

        $parent = $this->persistence->fetchTicket($tableName, $sourceTicketId);
        if ($parent === null) {
            return [];
        }

        if (!$this->permissionGuard->canRecord($context, $parent + ['module_name' => $moduleName], 'read')) {
            throw new PermissionDeniedException('You do not have permission to read the source ticket.');
        }

        $tierPrefix = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($tableName)
            ?? AppTier::workspace()->prefix();
        [$extractedSubject, $extractedBody] = $this->extractSourceContent(
            $tierPrefix, $sourceTicketId, $emailId, $commentId
        );
        $defaultSubject = $extractedSubject !== null && trim($extractedSubject) !== ''
            ? trim($extractedSubject) : '[Split] ' . (string) ($parent['subject'] ?? 'Ticket');
        $defaultDescription = $extractedBody !== null && trim($extractedBody) !== ''
            ? trim($extractedBody) : (string) ($parent['description'] ?? '');

        $isIsolated = AppTier::tryFromPrefix($tierPrefix)?->hasCapability('company_isolation') === true;

        return [
            'subject'         => mb_substr($defaultSubject, 0, 255),
            'description'     => $defaultDescription,
            'priority'        => (string) ($parent['priority'] ?? 'p3_medium'),
            'category'        => (string) ($parent['category'] ?? 'software'),
            'ticket_type'     => (string) ($parent['ticket_type'] ?? 'incident'),
            'is_sync_enabled' => (int) ($parent['is_sync_enabled'] ?? ($isIsolated ? 1 : 0)),
        ];
    }

    /**
     * Creates a new child ticket from a source ticket and optionally moves/links an email or comment.
     *
     * @param array<string, mixed> $payload
     * @return array{new_ticket_id: int, new_ticket_no: string, parent_ticket_id: int}
     */
    public function splitTicket(
        string $moduleName,
        string $tableName,
        int $sourceTicketId,
        array $payload,
        PermissionContext $context,
    ): array {
        $moveSource = !isset($payload['move_source']) || (bool) $payload['move_source'];
        $parentTicket = $this->loadAuthorizedSourceTicket(
            $moduleName, $tableName, $sourceTicketId, $context, $moveSource
        );
        $this->permissionGuard?->assertActionMfaStepUp($context, 'split_ticket', $moduleName);
        $this->permissionGuard?->assertOperationMfaStepUp($context, 'tickets', 'create');
        if ($moveSource) {
            $this->permissionGuard?->assertOperationMfaStepUp($context, $moduleName, 'edit');
        }
        $tierPrefix = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($tableName)
            ?? AppTier::workspace()->prefix();
        $emailId = isset($payload['email_id']) ? (int) $payload['email_id'] : 0;
        $commentId = isset($payload['comment_id']) ? (int) $payload['comment_id'] : 0;

        $this->assertLinkedSourcesBelongToTicket($tierPrefix, $sourceTicketId, $emailId, $commentId);

        $sourceSpec = [
            'table_name'       => $tableName,
            'tier_prefix'      => $tierPrefix,
            'source_ticket_id' => $sourceTicketId,
            'email_id'         => $emailId,
            'comment_id'       => $commentId,
            'move_source'      => $moveSource,
            'can_edit_source'  => $this->permissionGuard !== null
                && $this->permissionGuard->canRecord($context, $parentTicket + ['module_name' => $moduleName], 'edit'),
        ];

        $childAttributes = $this->buildChildTicketAttributes($sourceSpec, $payload, $parentTicket, $context);

        return $this->persistSplitTicketTransaction($sourceSpec, $parentTicket, $childAttributes);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadAuthorizedSourceTicket(
        string $moduleName,
        string $tableName,
        int $sourceTicketId,
        PermissionContext $context,
        bool $moveSource = true
    ): array {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('You do not have permission to split tickets.');
        }
        $this->assertTableMatchesActorTier($tableName, $context);
        if ($sourceTicketId <= 0) {
            throw new InvalidArgumentException('Invalid ticket identifier.');
        }

        if (
            !$this->permissionGuard->canView($context, $moduleName, $moduleName)
            || !$this->permissionGuard->canAction($context, 'split_ticket', $moduleName)
            || !$this->permissionGuard->canAction($context, 'create', 'tickets')
        ) {
            throw new PermissionDeniedException('You do not have permission to split tickets.');
        }

        $parentTicket = $this->persistence->fetchTicket($tableName, $sourceTicketId);
        if ($parentTicket === null) {
            throw new InvalidArgumentException('Source ticket does not exist.');
        }

        $requiredOp = $moveSource ? 'edit' : 'read';
        if (!$this->permissionGuard->canRecord($context, $parentTicket + ['module_name' => $moduleName], $requiredOp)) {
            throw new PermissionDeniedException('You do not have permission to access the source ticket.');
        }

        return $parentTicket;
    }

    private function assertTableMatchesActorTier(string $tableName, PermissionContext $context): void
    {
        $tier = AppTier::tryFromTierId($context->actorTierId);
        $expected = $tier !== null ? $tier->prefix() . 'mod_tickets_records' : '';
        if (!preg_match(self::IDENTIFIER_PATTERN, $tableName) || $expected === '' || $tableName !== $expected) {
            throw new PermissionDeniedException('Cross-tier ticket table access is forbidden.');
        }
    }

    /**
     * @param array<string, mixed> $sourceSpec
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $parentTicket
     * @return array<string, mixed>
     */
    private function buildChildTicketAttributes(
        array $sourceSpec,
        array $payload,
        array $parentTicket,
        PermissionContext $context
    ): array {
        $tierPrefix = (string) $sourceSpec['tier_prefix'];
        $sourceTicketId = (int) $sourceSpec['source_ticket_id'];
        $emailId = (int) $sourceSpec['email_id'];
        [$extractedSubject, $extractedBody] = $this->extractSourceContent(
            $tierPrefix,
            $sourceTicketId,
            $emailId,
            (int) $sourceSpec['comment_id']
        );

        $subject = trim((string) ($payload['subject'] ?? $extractedSubject ?? ''));
        if ($subject === '') {
            $subject = '[Split] ' . (string) ($parentTicket['subject'] ?? 'Ticket');
        }
        $description = trim((string) ($payload['description'] ?? $extractedBody ?? ''));
        if ($description === '') {
            $description = (string) ($parentTicket['description'] ?? '');
        }

        $moduleId = SqlNumberingPrefixRepository::resolveModuleId('tickets', $this->pdo, $tierPrefix) ?? 0;
        $ticketNo = $this->persistence->generateTicketNumber($moduleId, (string) $sourceSpec['table_name']);
        $preferredOwner = $context->actorUserId > 0 ? $context->actorUserId : (int) ($parentTicket['owner'] ?? 0);
        $resolvedOwner = SqlNumberingPrefixRepository::resolveFallbackOwnerId(
            $this->pdo,
            $tierPrefix,
            $preferredOwner
        );
        $ownerId = max(1, $resolvedOwner);

        return [
            'ticket_no'        => $ticketNo,
            'subject'          => $subject,
            'ticket_type'      => (string) ($payload['ticket_type'] ?? $parentTicket['ticket_type'] ?? 'incident'),
            'category'         => (string) ($payload['category'] ?? $parentTicket['category'] ?? 'software'),
            'priority'         => (string) ($payload['priority'] ?? $parentTicket['priority'] ?? 'p3_medium'),
            'company_id'       => (int) ($parentTicket['company_id'] ?? 1),
            'contract_id'      => !empty($parentTicket['contract_id']) ? (int) $parentTicket['contract_id'] : null,
            'source_ticket_id' => $sourceTicketId,
            'email_id'         => $emailId,
            'description'      => $description,
            'owner_id'         => $ownerId,
            'sync_enabled'     => $this->resolveChildSyncFlag($payload, $parentTicket, $tierPrefix),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $parentTicket
     */
    private function resolveChildSyncFlag(array $payload, array $parentTicket, string $tierPrefix): int
    {
        if (isset($payload['is_sync_enabled'])) {
            return (int) $payload['is_sync_enabled'] === 1 ? 1 : 0;
        }

        $defaultSync = AppTier::tryFromPrefix($tierPrefix)?->hasCapability('company_isolation') === true ? 1 : 0;

        return (int) ($parentTicket['is_sync_enabled'] ?? $defaultSync);
    }

    /**
     * @param array<string, mixed> $sourceSpec
     * @param array<string, mixed> $parentTicket
     * @param array<string, mixed> $childAttributes
     * @return array{new_ticket_id: int, new_ticket_no: string, parent_ticket_id: int}
     */
    private function persistSplitTicketTransaction(
        array $sourceSpec,
        array $parentTicket,
        array $childAttributes
    ): array {
        $tableName = (string) $sourceSpec['table_name'];
        $tierPrefix = (string) $sourceSpec['tier_prefix'];
        $sourceTicketId = (int) $sourceSpec['source_ticket_id'];
        $emailId = (int) $sourceSpec['email_id'];
        $commentId = (int) $sourceSpec['comment_id'];
        $moveSource = (bool) $sourceSpec['move_source'];
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $newTicketId = $this->persistence->insertChildTicketRecord($tableName, $parentTicket, $childAttributes);
            $this->persistence->copyTicketContacts($tierPrefix, $sourceTicketId, $newTicketId);

            if ($emailId > 0 && $moveSource) {
                $this->persistence->relinkEmailToSplitTicket($tierPrefix, $emailId, $sourceTicketId, $newTicketId);
            }
            if ($commentId > 0 && $moveSource) {
                $this->persistence->relinkCommentToSplitTicket($tierPrefix, $commentId, $sourceTicketId, $newTicketId);
            }

            $ticketNo = (string) $childAttributes['ticket_no'];
            $ownerId = (int) $childAttributes['owner_id'];
            $parentNo = (string) ($parentTicket['ticket_no'] ?? ('#' . $sourceTicketId));
            if (!empty($sourceSpec['can_edit_source'])) {
                $this->persistence->insertSplitSystemComment(
                    $tierPrefix,
                    $sourceTicketId,
                    "[System] Split child ticket: {$ticketNo} (#{$newTicketId})",
                    $ownerId
                );
            }
            $this->persistence->insertSplitSystemComment(
                $tierPrefix,
                $newTicketId,
                "[System] Split from parent ticket: {$parentNo} (#{$sourceTicketId})",
                $ownerId
            );

            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return [
                'new_ticket_id'    => $newTicketId,
                'new_ticket_no'    => $ticketNo,
                'parent_ticket_id' => $sourceTicketId,
            ];
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertLinkedSourcesBelongToTicket(
        string $tierPrefix,
        int $sourceTicketId,
        int $emailId,
        int $commentId
    ): void {
        if ($emailId > 0 && $this->persistence->fetchTicketEmail($tierPrefix, $sourceTicketId, $emailId) === null) {
            throw new InvalidArgumentException('Selected email does not belong to the source ticket.');
        }

        if (
            $commentId > 0
            && $this->persistence->fetchTicketComment($tierPrefix, $sourceTicketId, $commentId) === null
        ) {
            throw new InvalidArgumentException('Selected comment does not belong to the source ticket.');
        }
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function extractSourceContent(
        string $tierPrefix,
        int $sourceTicketId,
        int $emailId,
        int $commentId
    ): array {
        if ($emailId > 0) {
            $row = $this->persistence->fetchTicketEmail($tierPrefix, $sourceTicketId, $emailId);
            if ($row !== null) {
                $subj = isset($row['subject']) ? (string) $row['subject'] : null;
                $body = !empty($row['body_text'])
                    ? (string) $row['body_text']
                    : strip_tags((string) ($row['body_html'] ?? ''));

                return [$subj, $body];
            }
        }

        if ($commentId > 0) {
            $content = $this->persistence->fetchTicketComment($tierPrefix, $sourceTicketId, $commentId);
            if ($content !== null && trim($content) !== '') {
                $plain = trim(strip_tags($content));

                return [mb_substr($plain, 0, 80), $plain];
            }
        }

        return [null, null];
    }
}
