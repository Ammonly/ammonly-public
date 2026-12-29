<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailRecipientRepository;
use PDO;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;

/**
 * Service for searching CRM contacts, companies, users, and partners for webmail recipient autocomplete.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final class WebmailRecipientSearchService
{
    public const string RECIP_ALL = 'all';
    public const string RECIP_CONTACT = 'contact';
    public const string RECIP_COMPANY = 'company';
    public const string RECIP_USER = 'user';
    public const string RECIP_PARTNER = 'partner';

    private ?SqlWebmailRecipientRepository $repository = null;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?SqlWebmailRecipientRepository $repository = null,
        ?PermissionGuard $permissionGuard = null
    ) {
        $this->repository = $repository ?? (
            $this->pdo !== null
                ? new SqlWebmailRecipientRepository(
                    $this->pdo,
                    null,
                    $permissionGuard ?? new PermissionGuard(
                        new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($this->pdo),
                        new SqlProfilePermissionRepository($this->pdo)
                    )
                )
                : null
        );
    }

    /** @return list<array<string, mixed>> */
    public function searchRecipients(
        string $type,
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        return $this->searchAndDeduplicate($type, $query, $limit, $context);
    }

    /**
     * Collects and deduplicates candidate recipients matching query and type.
     *
     * @return list<array<string, mixed>>
     */
    public function searchAndDeduplicate(
        string $type,
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        if ($this->repository === null) {
            return [];
        }

        $recipients = $this->collectRecipients($type, $query, $limit, $context);
        return $this->deduplicateRecipients($recipients, $limit, $type);
    }

    /**
     * Collects candidate recipients across requested scopes.
     *
     * @return list<array<string, mixed>>
     */
    public function collectRecipients(
        string $type,
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        $recipients = [];
        if ($type === self::RECIP_ALL || $type === self::RECIP_USER) {
            $recipients = array_merge($recipients, $this->searchUsers($query, $limit, $context));
        }
        if ($type === self::RECIP_ALL || $type === self::RECIP_CONTACT) {
            $recipients = array_merge($recipients, $this->searchContacts($query, $limit, $context));
        }
        if ($type === self::RECIP_ALL || $type === self::RECIP_COMPANY) {
            $recipients = array_merge($recipients, $this->searchCompanies($query, $limit, $context));
        }
        if ($type === self::RECIP_ALL || $type === self::RECIP_PARTNER) {
            $recipients = array_merge($recipients, $this->searchPartners($query, $limit, $context));
        }

        return $recipients;
    }

    /**
     * Deduplicates candidate recipients by lowercase email address.
     *
     * @param list<array<string, mixed>> $recipients
     * @return list<array<string, mixed>>
     */
    public function deduplicateRecipients(array $recipients, int $limit, string $type): array
    {
        $unique = [];
        $filtered = [];
        foreach ($recipients as $item) {
            $emailKey = strtolower((string) ($item['email'] ?? ''));
            if ($emailKey !== '' && !isset($unique[$emailKey])) {
                $unique[$emailKey] = true;
                $filtered[] = $item;
            }
        }

        if (count($filtered) > $limit && $type === self::RECIP_ALL) {
            return array_slice($filtered, 0, $limit);
        }

        return $filtered;
    }

    /** @return list<array<string, mixed>> */
    public function searchContacts(string $query, int $limit, ?PermissionContext $context = null): array
    {
        return $this->repository !== null ? $this->repository->searchContacts($query, $limit, $context) : [];
    }

    /** @return list<array<string, mixed>> */
    public function searchCompanies(string $query, int $limit, ?PermissionContext $context = null): array
    {
        return $this->repository !== null ? $this->repository->searchCompanies($query, $limit, $context) : [];
    }

    /** @return list<array<string, mixed>> */
    public function searchUsers(string $query, int $limit, ?PermissionContext $context = null): array
    {
        return $this->repository !== null ? $this->repository->searchUsers($query, $limit, $context) : [];
    }

    /** @return list<array<string, mixed>> */
    public function searchPartners(string $query, int $limit, ?PermissionContext $context = null): array
    {
        return $this->repository !== null ? $this->repository->searchPartners($query, $limit, $context) : [];
    }
}
