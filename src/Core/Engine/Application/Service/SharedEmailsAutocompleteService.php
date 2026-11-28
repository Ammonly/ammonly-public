<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\SharedEmailsAutocompleteRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlSharedEmailsAutocompleteRepository;
use PDO;

/**
 * Application service resolving external person email suggestions for UIType 7009 (`shared_emails`).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class SharedEmailsAutocompleteService
{
    public function __construct(
        private SharedEmailsAutocompleteRepositoryInterface $repository,
    ) {
    }

    public static function fromPdo(?PDO $pdo, ?string $tablePrefix = null): ?self
    {
        if ($pdo === null) {
            return null;
        }

        return new self(new SqlSharedEmailsAutocompleteRepository($pdo, $tablePrefix));
    }

    /**
     * Searches people by name or email substring within the actor's authorized visibility scope.
     *
     * @param string                 $query           Raw search input.
     * @param int                    $limit           Bounded limit (`1..25`).
     * @param PermissionContext|null $context         Optional authenticated actor security context.
     * @param bool                   $includeContacts Whether actor may view contacts.
     * @param bool                   $includeUsers    Whether actor may view users.
     * @return list<array{first_name: string, last_name: string, email: string, source: string}>
     */
    public function search(
        string $query,
        int $limit = 10,
        ?PermissionContext $context = null,
        bool $includeContacts = true,
        bool $includeUsers = true
    ): array {
        if (!$includeContacts && !$includeUsers) {
            return [];
        }

        $trimmed = trim($query);
        if (mb_strlen($trimmed, 'UTF-8') < 2) {
            return [];
        }

        $safeLimit = min(25, max(1, $limit));

        return $this->repository->searchByQuery(
            mb_substr($trimmed, 0, 120, 'UTF-8'),
            $safeLimit,
            $context,
            $includeContacts,
            $includeUsers
        );
    }
}
