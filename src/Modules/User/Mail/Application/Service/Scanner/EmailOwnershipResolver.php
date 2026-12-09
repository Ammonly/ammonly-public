<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Scanner;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use PDO;

/**
 * Enterprise Email Ownership Resolver across tiers (p_, t_, c_).
 *
 * Resolves record owner, co-owners, and direction (inbound/outbound) based on
 * internal active user email accounts and RFC message recipient headers.
 *
 * @package App\Modules\Mail\Application\Service\Scanner
 */
final readonly class EmailOwnershipResolver
{
    public const string DIRECTION_INBOUND = 'inbound';
    public const string DIRECTION_OUTBOUND = 'outbound';

    private string $tablePrefix;

    /**
     * EmailOwnershipResolver constructor.
     *
     * @param PDO         $pdo         Database connection handle.
     * @param string|null $tablePrefix Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves record owner, co-owners, and direction from RFC message headers and internal user accounts.
     *
     * @param string        $fromEmail    Sender email address.
     * @param array<string> $toEmails     To recipient addresses.
     * @param array<string> $ccEmails     Cc recipient addresses.
     * @param array<string> $bccEmails    Bcc recipient addresses.
     * @param int           $defaultOwner Fallback owner ID from mailbox configuration.
     * @return array{owner: int, co_owners: array<int>, direction: string, created_by: int}
     */
    public function resolveOwnership(
        string $fromEmail,
        array $toEmails,
        array $ccEmails,
        array $bccEmails,
        int $defaultOwner,
        bool $isSentFolder = false
    ): array {
        $normalizedFrom = $this->cleanEmail($fromEmail);
        $allRecipients = [...$toEmails, ...$ccEmails, ...$bccEmails];
        $candidateEmails = array_values(array_unique(array_filter(
            array_map($this->cleanEmail(...), [$normalizedFrom, ...$allRecipients]),
            static fn(string $email): bool => $email !== ''
        )));
        $userMap = $this->loadActiveUserMap($candidateEmails);

        if ($isSentFolder && isset($userMap[$normalizedFrom])) {
            $ownerId = $userMap[$normalizedFrom];
            $coOwnerIds = $this->extractCoOwnersFromAddresses(
                $allRecipients,
                $userMap,
                $ownerId
            );

            return [
                'owner'      => $ownerId,
                'co_owners'  => $coOwnerIds,
                'direction'  => self::DIRECTION_OUTBOUND,
                'created_by' => $ownerId,
            ];
        }

        $primaryOwnerId = null;

        foreach ($allRecipients as $recipient) {
            $clean = $this->cleanEmail($recipient);
            if (isset($userMap[$clean])) {
                $primaryOwnerId = $userMap[$clean];
                break;
            }
        }

        $ownerId = $primaryOwnerId ?? ($defaultOwner > 0 ? $defaultOwner : 1);
        $coOwnerIds = $this->extractCoOwnersFromAddresses($allRecipients, $userMap, $ownerId);

        return [
            'owner'      => $ownerId,
            'co_owners'  => $coOwnerIds,
            'direction'  => self::DIRECTION_INBOUND,
            'created_by' => 1,
        ];
    }

    /**
     * Loads map of lowercase internal user emails to user primary key IDs.
     *
     * @param array<string>|null $filterEmails Optional lowercase emails to restrict the query.
     * @return array<string, int> Map of email => user_id.
     */
    public function loadActiveUserMap(?array $filterEmails = null): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $stmt = $this->prepareActiveUsersStatement($table, $filterEmails);
        if ($stmt === null) {
            return [];
        }

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $email = $this->cleanEmail((string) ($row['email'] ?? ''));
            if ($email !== '') {
                $map[$email] = (int) $row['id'];
            }
        }

        return $map;
    }

    /** @param array<string>|null $filterEmails */
    private function prepareActiveUsersStatement(string $quotedTable, ?array $filterEmails): ?\PDOStatement
    {
        if ($filterEmails === null) {
            $sql = "SELECT `id`, `email` FROM {$quotedTable} "
                . "WHERE `status` = 'active' AND `special_access` = 1 LIMIT 5000";
            $stmt = $this->pdo->query($sql);

            return $stmt !== false ? $stmt : null;
        }

        $cleanEmails = array_values(array_unique(array_filter(
            array_map($this->cleanEmail(...), $filterEmails),
            static fn(string $email): bool => $email !== ''
        )));
        $stmt = null;
        if ($cleanEmails !== []) {
            $placeholders = implode(', ', array_fill(0, count($cleanEmails), '?'));
            $sql = "SELECT `id`, `email` FROM {$quotedTable} "
                . "WHERE `status` = 'active' AND `special_access` = 1 AND LOWER(`email`) IN ({$placeholders})";
            $prepared = $this->pdo->prepare($sql);
            if ($prepared !== false) {
                $prepared->execute($cleanEmails);
                $stmt = $prepared;
            }
        }

        return $stmt;
    }

    /**
     * Extracts distinct internal user IDs from recipient addresses excluding the primary owner.
     *
     * @param array<string>      $addresses Recipient email list.
     * @param array<string, int> $userMap   Active user mapping.
     * @param int                $ownerId   Primary owner ID to exclude.
     * @return array<int> Sorted distinct co-owner user IDs.
     */
    public function extractCoOwnersFromAddresses(array $addresses, array $userMap, int $ownerId): array
    {
        $coOwners = [];
        foreach ($addresses as $addr) {
            $clean = $this->cleanEmail($addr);
            if (isset($userMap[$clean])) {
                $uid = $userMap[$clean];
                if ($uid !== $ownerId) {
                    $coOwners[$uid] = $uid;
                }
            }
        }

        return array_values($coOwners);
    }

    /**
     * Resolves all possible BCC / hidden recipient addresses from headers.
     *
     * @param MailMessageDetailDto $detail Message detail payload.
     * @return array<string> List of detected BCC addresses.
     */
    public function resolveAllBccAddresses(MailMessageDetailDto $detail): array
    {
        $bcc = $detail->bcc;
        $headers = $detail->headers;

        $checkKeys = ['delivered-to', 'x-original-to', 'envelope-to', 'x-envelope-to'];
        foreach ($checkKeys as $key) {
            if (!empty($headers[$key])) {
                $clean = $this->cleanEmail((string) $headers[$key]);
                if ($clean !== '') {
                    $bcc[] = $clean;
                }
            }
        }

        return array_values(array_unique($bcc));
    }

    /**
     * Filters inbound recipient-derived co-owners according to `mail.inbound_co_owners_from_recipients` (`#166`).
     *
     * @param array<int>    $coOwnerIds
     * @param array<string> $recipientEmails
     * @return array<int>
     */
    public function filterInboundRecipientCoOwners(
        array $coOwnerIds,
        array $recipientEmails,
        int $scannedMailboxOwner,
    ): array {
        $policy = strtolower(trim(RuntimeSettingResolver::getString(
            'mail.inbound_co_owners_from_recipients',
            $this->pdo,
            $this->tablePrefix,
            'matched_mailboxes_only'
        )));
        if ($coOwnerIds === [] || in_array($policy, ['none', 'off'], true)) {
            return [];
        }
        if ($policy === 'all_internal_recipients') {
            return $coOwnerIds;
        }
        $allowedOwners = $this->resolveAllowedInboundMailboxOwners($recipientEmails, $scannedMailboxOwner);

        return array_values(array_filter(
            $coOwnerIds,
            static fn(int $uid): bool => in_array($uid, $allowedOwners, true)
        ));
    }

    /**
     * @param array<string> $recipientEmails
     * @return array<int>
     */
    private function resolveAllowedInboundMailboxOwners(array $recipientEmails, int $scannedMailboxOwner): array
    {
        $mbTbl = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $mbTbl) === []) {
            return $scannedMailboxOwner > 0 ? [$scannedMailboxOwner] : [];
        }
        $cleanEmails = array_values(array_unique(array_filter(
            array_map($this->cleanEmail(...), $recipientEmails),
            static fn(string $e): bool => $e !== ''
        )));
        if ($cleanEmails === []) {
            return [];
        }
        $ph = implode(', ', array_fill(0, count($cleanEmails), '?'));
        $qMb = SqlIdentifierValidator::quote($mbTbl);
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT `owner` FROM {$qMb} WHERE `special_access` = 1 AND LOWER(`email`) IN ({$ph})"
        );

        return ($stmt !== false && $stmt->execute($cleanEmails))
            ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))
            : [];
    }

    /**
     * Normalizes and extracts pure lowercase email address without display name brackets.
     */
    public function cleanEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m)) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
