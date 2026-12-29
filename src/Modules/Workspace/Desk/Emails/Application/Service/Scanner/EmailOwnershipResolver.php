<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Scanner;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailScannerMatchRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailScannerMatchRepository;
use PDO;

/**
 * Enterprise Email Ownership Resolver across tiers (`t1_`, `t2_`, `t3_`).
 *
 * Resolves record owner, co-owners, and direction (inbound/outbound) based on
 * internal active user email accounts and RFC message recipient headers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Scanner
 */
final readonly class EmailOwnershipResolver
{
    public const string DIRECTION_INBOUND = 'inbound';
    public const string DIRECTION_OUTBOUND = 'outbound';

    private string $tablePrefix;
    private EmailScannerMatchRepositoryInterface $matchRepo;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailScannerMatchRepositoryInterface $matchRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->matchRepo = $matchRepo ?? new SqlEmailScannerMatchRepository($this->pdo, $this->tablePrefix);
    }

    /**
     * Resolves record owner, co-owners, and direction from RFC message headers and internal user accounts.
     *
     * @param array<string> $toEmails
     * @param array<string> $ccEmails
     * @param array<string> $bccEmails
     * @return array{owner: int, co_owners: array<int>, direction: string, created_by: int}
     */
    public function resolveOwnership(
        string $fromEmail,
        array $toEmails,
        array $ccEmails,
        array $bccEmails,
        int $defaultOwner,
        bool $isSentFolder = false,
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

            return [
                'owner'      => $ownerId,
                'co_owners'  => $this->extractCoOwnersFromAddresses($allRecipients, $userMap, $ownerId),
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

        return [
            'owner'      => $ownerId,
            'co_owners'  => $this->extractCoOwnersFromAddresses($allRecipients, $userMap, $ownerId),
            'direction'  => self::DIRECTION_INBOUND,
            'created_by' => 1,
        ];
    }

    /**
     * Loads map of lowercase internal user emails to user primary key IDs.
     *
     * @param array<string>|null $filterEmails
     * @return array<string, int>
     */
    public function loadActiveUserMap(?array $filterEmails = null): array
    {
        return $this->matchRepo->loadActiveUserEmailMap($filterEmails);
    }

    /**
     * Extracts distinct internal user IDs from recipient addresses excluding the primary owner.
     *
     * @param array<string>      $addresses
     * @param array<string, int> $userMap
     * @return array<int>
     */
    public function extractCoOwnersFromAddresses(array $addresses, array $userMap, int $ownerId): array
    {
        $coOwners = [];
        foreach ($addresses as $addr) {
            $clean = $this->cleanEmail($addr);
            if (isset($userMap[$clean]) && $userMap[$clean] !== $ownerId) {
                $uid = $userMap[$clean];
                $coOwners[$uid] = $uid;
            }
        }

        return array_values($coOwners);
    }

    /**
     * Resolves all possible BCC / hidden recipient addresses from headers.
     *
     * @return array<string>
     */
    public function resolveAllBccAddresses(MailMessageDetailDto $detail): array
    {
        $bcc = $detail->bcc;
        $headers = $detail->headers;
        foreach (['delivered-to', 'x-original-to', 'envelope-to', 'x-envelope-to'] as $key) {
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
        $cleanEmails = array_values(array_unique(array_filter(
            array_map($this->cleanEmail(...), $recipientEmails),
            static fn(string $e): bool => $e !== ''
        )));
        $allowedOwners = $this->matchRepo->findActiveMailboxOwnersByEmails($cleanEmails, $scannedMailboxOwner);

        return array_values(array_filter(
            $coOwnerIds,
            static fn(int $uid): bool => in_array($uid, $allowedOwners, true)
        ));
    }

    /**
     * Normalizes and extracts pure lowercase email address without display name brackets.
     */
    public function cleanEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m) === 1) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
