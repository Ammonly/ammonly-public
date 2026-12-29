<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlCmsSalesSyncSchemaInspector;

/**
 * Resolves Shop customer/guest/company records into canonical CRM Company and Contact IDs.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsSalesIdentityBridge
{
    public function __construct(
        private SqlCmsSalesSyncSchemaInspector $schema,
        private WorkspaceIdentityResolverService $identityResolver,
    ) {
    }

    /**
     * @param array<string, mixed>|null $user
     * @return array{workspace_company_id: ?int, workspace_contact_id: ?int}
     */
    public function resolveCompanyAndContact(
        ?int $shopCompanyId,
        ?int $shopContactId,
        string $firstName,
        string $lastName,
        string $email,
        ?string $phone = null,
        ?array $user = null,
    ): array {
        $crmCompanyId = $this->resolveCompanyId($shopCompanyId, $user);
        $crmContactId = $email !== ''
            ? $this->identityResolver->resolveOrCreateContact(
                $firstName,
                $lastName,
                $email,
                $phone,
                $crmCompanyId,
                [],
                $shopContactId
            )
            : null;

        return ['workspace_company_id' => $crmCompanyId, 'workspace_contact_id' => $crmContactId];
    }

    /** @param array<string, mixed>|null $user */
    private function resolveCompanyId(?int $shopCompanyId, ?array $user): ?int
    {
        if ($shopCompanyId !== null && $shopCompanyId > 0) {
            $company = $this->schema->findShopCompanySummary($shopCompanyId);
            if ($company !== null) {
                return $this->identityResolver->resolveOrCreateCompany(
                    (string) ($company['company_name'] ?? ''),
                    (string) ($company['vat_id'] ?? ''),
                    $company,
                    $shopCompanyId
                );
            }
        }
        $compName = trim((string) ($user['company_name'] ?? ''));
        $vatId = trim((string) ($user['vat_id'] ?? ''));

        return ($compName !== '' || $vatId !== '')
            ? $this->identityResolver->resolveOrCreateCompany($compName, $vatId)
            : null;
    }
}
