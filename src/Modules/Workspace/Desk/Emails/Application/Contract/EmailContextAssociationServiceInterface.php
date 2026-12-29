<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for Email Context Association Service.
 *
 * Automatically detects, associates, caches, links, and unlinks CRM records
 * (Company, Partner, Contact, Process, Subprocess) from viewing email messages in Webmail.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Contract
 */
interface EmailContextAssociationServiceInterface
{
    /**
     * Resolves existing or automatically detects and links CRM associations for an email message.
     *
     * @param int                    $mailboxId    Client mailbox primary key.
     * @param string                 $folder       Mail folder name (e.g. 'INBOX').
     * @param string                 $uid          Message unique identifier.
     * @param int                    $userId       Authenticated user ID.
     * @param bool                   $forceRefresh Whether to re-scan and re-match entities.
     * @param PermissionContext|null $context      Optional per-request permission context.
     * @return array{
     *     company: ?array{id: int, name: string, url: string},
     *     partner: ?array{id: int, name: string, email: string, url: string},
     *     contact: ?array{id: int, name: string, email: string, url: string},
     *     process: ?array{id: int, type: string, name: string, url: string},
     *     subprocess: ?array{id: int, type: string, name: string, url: string},
     *     email_record_id: ?int,
     *     has_associations: bool
     * }
     */
    public function detectAndAssociate(
        int $mailboxId,
        string $folder,
        string $uid,
        int $userId,
        bool $forceRefresh = false,
        ?PermissionContext $context = null,
    ): array;

    /**
     * Links a specific CRM record manually to the email message.
     *
     * @param int                    $mailboxId    Mailbox ID.
     * @param string                 $folder       Mail folder.
     * @param string                 $uid          Message UID.
     * @param string                 $relationType Relation type ('company', 'partner', 'contact', etc.).
     * @param int                    $recordId     Target record ID.
     * @param int                    $userId       Authenticated user ID.
     * @param PermissionContext|null $context      Optional per-request permission context.
     * @return array{
     *     company: ?array{id: int, name: string, url: string},
     *     partner: ?array{id: int, name: string, email: string, url: string},
     *     contact: ?array{id: int, name: string, email: string, url: string},
     *     process: ?array{id: int, type: string, name: string, url: string},
     *     subprocess: ?array{id: int, type: string, name: string, url: string},
     *     email_record_id: ?int,
     *     has_associations: bool
     * }
     */
    public function linkRelation(
        int $mailboxId,
        string $folder,
        string $uid,
        string $relationType,
        int $recordId,
        int $userId,
        ?PermissionContext $context = null,
    ): array;

    /**
     * Unlinks a specific CRM relation type (or all) from the email record.
     *
     * @param int                    $mailboxId    Mailbox ID.
     * @param string                 $folder       Mail folder.
     * @param string                 $uid          Message UID.
     * @param string                 $relationType Relation type to unlink (e.g. 'company' or 'all').
     * @param int                    $userId       Authenticated user ID.
     * @param PermissionContext|null $context      Optional per-request permission context.
     * @return array{
     *     company: ?array{id: int, name: string, url: string},
     *     partner: ?array{id: int, name: string, email: string, url: string},
     *     contact: ?array{id: int, name: string, email: string, url: string},
     *     process: ?array{id: int, type: string, name: string, url: string},
     *     subprocess: ?array{id: int, type: string, name: string, url: string},
     *     email_record_id: ?int,
     *     has_associations: bool
     * }
     */
    public function unlinkRelation(
        int $mailboxId,
        string $folder,
        string $uid,
        string $relationType,
        int $userId,
        ?PermissionContext $context = null,
    ): array;
}
