<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerEmailVerificationRepository;
use PDO;

/**
 * Outbound `CMS -> Workspace` customer identity (`mod_users_records` -> `#45/#47`) and catalog ID
 * mapping repository via `PDO` and `core_sync_identity_map`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsCustomerIdentitySyncRepository
{
    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo
    ) {
    }

    public function syncCmsCustomerToWorkspace(int $cmsUserId): ?int
    {
        $cmsPrefix = AppTier::cms()->prefix();
        $cmsUsersTbl = AppTier::cms()->moduleTable('users');
        $cmsPdo = $this->repo->getPdo();
        $canSync = $cmsUserId > 0
            && $this->repo->tableExists($cmsUsersTbl)
            && $this->repo->tableExists(AppTier::workspace()->moduleTable('contacts'))
            && SqlCmsCustomerEmailVerificationRepository::isCustomerEmailVerified($cmsPdo, $cmsUserId, $cmsPrefix);
        if (!$canSync) {
            return null;
        }
        $uCols = SqlTableSchemaHelper::getTableColumns($cmsPdo, $cmsUsersTbl);
        $b2bVerCol = isset($uCols['b2b_membership_verified'])
            ? '`b2b_membership_verified`'
            : '0 AS `b2b_membership_verified`';
        $stmt = $cmsPdo->prepare(
            'SELECT `id`, `email`, `first_name`, `last_name`, `phone`, `company_name`, `vat_id`, '
            . "`company_id`, `account_type`, `special_access`, {$b2bVerCol} "
            . "FROM `{$cmsUsersTbl}` WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $cmsUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user) || trim((string) ($user['email'] ?? '')) === '') {
            return null;
        }
        $addr = $this->fetchDefaultCmsAddress($cmsPdo, $cmsUserId);

        return SyncExecutionContext::runSuppressed(
            fn(): ?int => $this->syncLoadedCmsUserToWorkspace($cmsPdo, $user, $addr)
        );
    }

    /**
     * @param array<string, mixed>      $user
     * @param array<string, mixed>|null $addr
     */
    private function syncLoadedCmsUserToWorkspace(
        PDO $cmsPdo,
        array $user,
        ?array $addr,
    ): ?int {
        $cmsUsersTbl = AppTier::cms()->moduleTable('users');
        $resolver = new WorkspaceIdentityResolverService(
            $cmsPdo,
            null,
            $this->repo->identityMap()
        );
        [$cmsCompanyId, $wsCompanyId] = $this->syncCustomerCompany($cmsPdo, $resolver, $user, $addr ?? []);
        if ($cmsCompanyId !== null && (int) ($user['company_id'] ?? 0) !== $cmsCompanyId) {
            $cmsPdo->prepare("UPDATE `{$cmsUsersTbl}` SET `company_id` = :cid WHERE `id` = :uid")
                ->execute([':cid' => $cmsCompanyId, ':uid' => (int) $user['id']]);
        }

        $email = strtolower(trim((string) $user['email']));
        $rawFirst = ($user['first_name'] ?? '') !== '' ? $user['first_name'] : ($addr['first_name'] ?? 'Customer');
        $rawLast = ($user['last_name'] ?? '') !== '' ? $user['last_name'] : ($addr['last_name'] ?? 'CMS');
        $first = trim((string) $rawFirst);
        $last = trim((string) $rawLast);
        $rawPhone = trim((string) (($user['phone'] ?? '') !== '' ? $user['phone'] : ($addr['phone'] ?? '')));
        $phone = $rawPhone !== '' ? $rawPhone : null;
        $cmsContactId = $this->upsertCmsContactForUser(
            $cmsPdo, $email, $first, $last, $phone, $cmsCompanyId, $addr ?? []
        );
        $wsContactId = $resolver->resolveOrCreateContact(
            $first,
            $last,
            $email,
            $phone,
            $wsCompanyId,
            [
                'company_name'    => $user['company_name'] ?? ($addr['company_name'] ?? ''),
                'street'          => $addr['street'] ?? '',
                'building_number' => $addr['building_number'] ?? '',
                'postal_code'     => $addr['postal_code'] ?? '',
                'city'            => $addr['city'] ?? '',
                'country'         => $addr['country_code'] ?? '',
            ],
            $cmsContactId
        );
        if ($wsContactId !== null && $cmsContactId !== null) {
            $this->repo->recordIdentityMapping('contacts', $wsContactId, 'cms_contacts', $cmsContactId);
        }

        return $wsContactId ?? $wsCompanyId;
    }

    public function resolveWorkspaceContactIdForCmsUser(int $cmsUserId): ?int
    {
        if ($cmsUserId <= 0 || !$this->repo->tableExists(AppTier::workspace()->moduleTable('contacts'))) {
            return null;
        }

        return $this->syncCmsCustomerToWorkspace($cmsUserId);
    }

    /** @return array{products: array<int, int>, services: array<int, int>} CMS ID => Workspace ID */
    public function preloadWorkspaceCatalogIdsByCmsId(): array
    {
        $products = array_flip($this->repo->preloadCatalogIdMap('products'));
        $services = array_flip($this->repo->preloadCatalogIdMap('services'));

        return ['products' => $products, 'services' => $services];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $addr
     * @return array{0: ?int, 1: ?int}
     */
    private function syncCustomerCompany(
        PDO $cmsPdo, WorkspaceIdentityResolverService $resolver, array $user, array $addr
    ): array {
        $cmsPrefix = AppTier::cms()->prefix();
        $cmsCompId = !empty($user['company_id']) ? (int) $user['company_id'] : null;
        $compName = trim((string) ($user['company_name'] ?: ($addr['company_name'] ?? '')));
        $vatId = trim((string) ($user['vat_id'] ?: ($addr['vat_id'] ?? '')));
        if ($cmsCompId === null && $compName === '' && $vatId === '') {
            return [null, null];
        }
        $isB2bVerified = !empty($user['b2b_membership_verified']);
        $manualApproval = strtolower(trim(RuntimeSettingResolver::getString(
            'cms.b2b_vat_link_mode', $cmsPdo, $cmsPrefix, 'manual_workspace_approval'
        ))) !== 'auto_link_verified_email';
        $preCollides = $manualApproval
            && !$isB2bVerified
            && $this->collidesWithExistingForeignWorkspaceCompany($resolver, $compName, $vatId, $cmsCompId);
        if (!$preCollides) {
            [$cmsCompId, $compName, $vatId] = $this->ensureCmsCompanyRow(
                $cmsPdo, $cmsCompId, $compName, $vatId, $user, $addr
            );
        }
        if (
            $preCollides
            || ($manualApproval
                && !$isB2bVerified
                && $this->collidesWithExistingForeignWorkspaceCompany($resolver, $compName, $vatId, $cmsCompId))
        ) {
            return [null, null];
        }
        $wsCompId = $compName !== ''
            ? $resolver->resolveOrCreateCompany($compName, $vatId, [
                'company_street'          => $addr['street'] ?? '',
                'company_building_number' => $addr['building_number'] ?? '',
                'company_postal_code'     => $addr['postal_code'] ?? '',
                'company_city'            => $addr['city'] ?? '',
                'company_country'         => $addr['country_code'] ?? '',
                'email'                   => $user['email'],
                'phone'                   => $user['phone'] ?? '',
            ], $cmsCompId, !$manualApproval || $isB2bVerified)
            : null;
        if ($wsCompId !== null && $cmsCompId !== null) {
            $this->repo->recordIdentityMapping('companies', $wsCompId, 'cms_companies', $cmsCompId);
        }

        return [$cmsCompId, $wsCompId];
    }

    private function collidesWithExistingForeignWorkspaceCompany(
        WorkspaceIdentityResolverService $resolver, string $compName, string $vatId, ?int $cmsCompId
    ): bool {
        $existingWsId = $resolver->findExistingCompanyId($compName, $vatId);
        if ($existingWsId === null) {
            return false;
        }
        $mappedWsId = ($cmsCompId !== null && $cmsCompId > 0)
            ? $this->repo->resolveMappedTargetId('cms', 'cms_companies', $cmsCompId, 'workspace', 'companies')
            : null;

        return $mappedWsId === null || $mappedWsId !== $existingWsId;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $addr
     * @return array{0: ?int, 1: string, 2: string}
     */
    private function ensureCmsCompanyRow(
        PDO $cmsPdo, ?int $cmsCompId, string $compName, string $vatId, array $user, array $addr
    ): array {
        $cmsCompaniesTbl = AppTier::cms()->moduleTable('companies');
        if (!$this->repo->tableExists($cmsCompaniesTbl)) {
            return [$cmsCompId, $compName, $vatId];
        }
        if ($cmsCompId !== null) {
            $stmt = $cmsPdo->prepare("SELECT `company_name`, `vat_id` FROM `{$cmsCompaniesTbl}` WHERE `id` = :id");
            $stmt->execute([':id' => $cmsCompId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $compName = $compName !== '' ? $compName : trim((string) ($row['company_name'] ?? ''));
                $vatId = $vatId !== '' ? $vatId : trim((string) ($row['vat_id'] ?? ''));
            }

            return [$cmsCompId, $compName, $vatId];
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsCompaniesTbl}` (`company_name`, `vat_id`, `country_code`, `email`, `phone`) "
            . 'VALUES (:nm, :vat, :cc, :em, :ph)'
        )->execute([
            ':nm' => $compName !== '' ? $compName : $vatId, ':vat' => $vatId,
            ':cc' => (string) ($addr['country_code'] ?? ''), ':em' => (string) $user['email'],
            ':ph' => $user['phone'] ?? null,
        ]);

        return [(int) $cmsPdo->lastInsertId(), $compName, $vatId];
    }

    /** @param array<string, mixed> $addr */
    private function upsertCmsContactForUser(
        PDO $cmsPdo, string $email, string $first, string $last, ?string $phone, ?int $cmsCompId, array $addr
    ): ?int {
        $cmsContactsTbl = AppTier::cms()->moduleTable('contacts');
        if (!$this->repo->tableExists($cmsContactsTbl)) {
            return null;
        }
        $chk = $cmsPdo->prepare("SELECT `id` FROM `{$cmsContactsTbl}` WHERE LOWER(`email`) = :em LIMIT 1");
        $chk->execute([':em' => $email]);
        $existingId = (int) ($chk->fetchColumn() ?: 0);
        if ($existingId > 0) {
            $cmsPdo->prepare(
                "UPDATE `{$cmsContactsTbl}` SET `first_name` = :fn, `last_name` = :ln, "
                . '`phone` = COALESCE(:ph, `phone`), `company_id` = COALESCE(:cmp, `company_id`) WHERE `id` = :id'
            )->execute([
                ':fn' => $first, ':ln' => $last, ':ph' => $phone, ':cmp' => $cmsCompId, ':id' => $existingId,
            ]);

            return $existingId;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsContactsTbl}` (`company_id`, `first_name`, `last_name`, `email`, `phone`, "
            . '`street`, `building_number`, `postal_code`, `city`, `country_code`) '
            . 'VALUES (:cmp, :fn, :ln, :em, :ph, :str, :bld, :pst, :cty, :cc)'
        )->execute([
            ':cmp' => $cmsCompId, ':fn' => $first, ':ln' => $last, ':em' => $email, ':ph' => $phone,
            ':str' => $addr['street'] ?? null, ':bld' => $addr['building_number'] ?? null,
            ':pst' => $addr['postal_code'] ?? null, ':cty' => $addr['city'] ?? null,
            ':cc'  => (string) ($addr['country_code'] ?? ''),
        ]);

        return (int) $cmsPdo->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function fetchDefaultCmsAddress(PDO $cmsPdo, int $cmsUserId): array
    {
        $addrTbl = AppTier::cms()->moduleTable('customer_addresses');
        if (!$this->repo->tableExists($addrTbl)) {
            return [];
        }
        $stmt = $cmsPdo->prepare(
            'SELECT `first_name`, `last_name`, `phone`, `company_name`, `vat_id`, `street`, '
            . '`building_number`, `postal_code`, `city`, `country_code` '
            . "FROM `{$addrTbl}` WHERE `user_id` = :uid AND `special_access` = 1 "
            . 'ORDER BY `is_default` DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute([':uid' => $cmsUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
