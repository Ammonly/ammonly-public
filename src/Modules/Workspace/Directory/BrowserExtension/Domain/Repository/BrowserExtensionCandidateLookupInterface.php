<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Read-only lookup contract for matching incoming extension contact candidates against
 * existing CRM contacts (duplicate detection) and CRM companies (NIP / domain / name matching).
 *
 * Returned rows include governance columns (`owner`, `co_owners`, `shared_with`, `special_access`)
 * so the application service enforces `PermissionGuard::canRecord()` before exposing any match.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository
 */
interface BrowserExtensionCandidateLookupInterface
{
    /**
     * Queries active (`special_access = 1`) contact rows matching any of the given emails or phones.
     *
     * @param list<string> $emails Lowercase email addresses.
     * @param list<string> $phones Normalized phone numbers.
     * @return list<array<string, mixed>>
     */
    public function findCandidateContactDuplicates(array $emails, array $phones): array;

    /**
     * Queries active (`special_access = 1`) company rows matching tax IDs, corporate domains, or company names.
     *
     * @param list<string> $taxIds    Digits-only tax identifiers (NIP).
     * @param list<string> $domains   Lowercase corporate domains.
     * @param list<string> $names     Trimmed organization names.
     * @return list<array<string, mixed>>
     */
    public function findCandidateCompanies(array $taxIds, array $domains, array $names): array;
}
