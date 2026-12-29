<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Settings\Domain\Repository\CmsGuestBindingRepositoryInterface;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsGuestBindingRepository;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Evaluates Storefront capabilities (`shop.manage_cart`, `shop.place_order`, order tracking, etc.)
 * strictly via `PermissionGuard` against dynamic `s_core_api_key_records` (`guest_shop`) and
 * tier-4 `Profiles (#83)` + `Access` — zero hardcoded guest action matrices.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Security
 */
final readonly class CmsCapabilityGateService
{
    public const int PROFILE_STOREFRONT_CUSTOMER = 3;
    public const int PROFILE_STOREFRONT_GUEST = 2;

    /** @var list<string> Modules where `ephemeral_token` ownership blocks unauthenticated enumeration. */
    private const array EPHEMERAL_TOKEN_MODULES = ['cms_orders', 'orders'];

    private ?CmsGuestBindingRepositoryInterface $bindingRepository;

    public function __construct(
        private PermissionGuard $permissionGuard,
        PDO|CmsGuestBindingRepositoryInterface|null $bindingSource = null,
    ) {
        $this->bindingRepository = $bindingSource instanceof PDO
            ? new SqlCmsGuestBindingRepository($bindingSource)
            : $bindingSource;
    }

    public static function fromPdo(?PDO $pdo): ?self
    {
        if ($pdo === null) {
            return null;
        }
        $bindingRepo = new SqlCmsGuestBindingRepository($pdo);
        if (!$bindingRepo->hasSeededShopProfileActions()) {
            return null;
        }

        $accessRepo = $bindingRepo->hasShopAccessModulesTable()
            ? new SqlAccessRepository($pdo, tablePrefix: CmsTierContext::prefix())
            : null;

        return new self(
            new PermissionGuard(
                accessRepo: $accessRepo,
                profileRepo: new SqlProfilePermissionRepository($pdo, tablePrefix: CmsTierContext::prefix())
            ),
            $bindingRepo
        );
    }

    public function isActionPermitted(
        ServerRequestInterface $request,
        ?int $customerId,
        string $action,
        ?string $module = null,
    ): bool {
        $context = $this->resolveStorefrontActorContext($request, $customerId);

        return $this->permissionGuard->canAction($context, $action, $module);
    }

    /**
     * Global verified-customer order read gate: strictly requires an active, authenticated,
     * email-verified customer whose assigned Profile + Access permit viewing `cms_orders` / `orders`.
     */
    public function isVerifiedCustomerOrderViewPermitted(
        ServerRequestInterface $request,
        ?CmsCustomer $customer
    ): bool {
        if (!$this->isEligibleVerifiedCustomer($customer)) {
            return false;
        }

        return $this->isViewPermitted($request, $customer->id, 'cms_orders')
            || $this->isViewPermitted($request, $customer->id, 'orders');
    }

    /**
     * Global verified-customer order action gate: requires an email-verified customer + profile action capability.
     */
    public function isVerifiedCustomerOrderActionPermitted(
        ServerRequestInterface $request,
        ?CmsCustomer $customer,
        string $action,
        string $module = 'cms_orders'
    ): bool {
        if (!$this->isEligibleVerifiedCustomer($customer)) {
            return false;
        }

        return $this->isActionPermitted($request, $customer->id, $action, $module);
    }

    private function isEligibleVerifiedCustomer(?CmsCustomer $customer): bool
    {
        return $customer !== null
            && $customer->id > 0
            && $customer->canAccessAuthenticatedAccount()
            && $customer->emailVerified;
    }

    /**
     * Evaluates read capability, enforcing `ephemeral_token` on guest order views when configured on `guest_shop`.
     */
    public function isViewPermitted(
        ServerRequestInterface $request,
        ?int $customerId,
        string $module,
        ?string $ephemeralToken = null,
    ): bool {
        $isGuest = $customerId === null || $customerId <= 0;
        if ($isGuest) {
            $guestBinding = $this->resolveGuestApiAccountBinding();
            if (
                $guestBinding['ownership_mode'] === 'ephemeral_token'
                && in_array($module, self::EPHEMERAL_TOKEN_MODULES, true)
                && trim((string) $ephemeralToken) === ''
            ) {
                return false;
            }
        }

        $context = $this->resolveStorefrontActorContext($request, $customerId);

        return $this->permissionGuard->canView($context, $module, $module);
    }

    /**
     * Evaluates record mutation (`create`, `edit`, `delete`) dynamically via profile capabilities & `ephemeral_token`.
     */
    public function isRecordMutationPermitted(
        ServerRequestInterface $request,
        ?int $customerId,
        string $operation,
        string $module,
        ?string $ephemeralToken = null,
    ): bool {
        $isGuest = $customerId === null || $customerId <= 0;
        if (
            $isGuest
            && $operation !== 'create'
            && $this->resolveGuestApiAccountBinding()['ownership_mode'] === 'ephemeral_token'
            && trim((string) $ephemeralToken) === ''
        ) {
            return false;
        }

        $context = $this->resolveStorefrontActorContext($request, $customerId);

        return $this->permissionGuard->canAction($context, $operation, $module);
    }

    public function resolveStorefrontActorContext(
        ServerRequestInterface $request,
        ?int $customerId,
    ): PermissionContext {
        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
        [$actorId, $profileId, $accessId] = $this->resolveActorIdentityTuple($customerId);

        return new PermissionContext(
            actorUserId: $actorId,
            actorIp: $ip,
            isSuperuser: false,
            ownerScopeEnabled: true,
            actorProfileId: $profileId,
            actorTierId: 4,
            actorAccessId: $accessId,
        );
    }

    /**
     * Resolves `(bound_user_id, profile_id, access_id, ownership_mode)` dynamically from `s_core_api_key_records`.
     *
     * @return array{bound_user_id: int, profile_id: int, access_id: int, ownership_mode: string}
     */
    public function resolveGuestApiAccountBinding(): array
    {
        $fallback = [
            'bound_user_id'  => 0,
            'profile_id'     => self::PROFILE_STOREFRONT_GUEST,
            'access_id'      => 2,
            'ownership_mode' => 'ephemeral_token',
        ];
        if ($this->bindingRepository === null || !$this->bindingRepository->hasShopApiKeysTable()) {
            return $fallback;
        }

        $row = $this->bindingRepository->fetchGuestApiKeyRow();
        if ($row === null) {
            return $fallback;
        }

        return $this->hydrateGuestBindingFromRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{bound_user_id: int, profile_id: int, access_id: int, ownership_mode: string}
     */
    private function hydrateGuestBindingFromRow(array $row): array
    {
        if ((int) ($row['special_access'] ?? 1) !== 1) {
            return [
                'bound_user_id'  => 0,
                'profile_id'     => 0,
                'access_id'      => 0,
                'ownership_mode' => 'ephemeral_token',
            ];
        }

        $profId = isset($row['profile_id']) && (int) $row['profile_id'] > 0 ? (int) $row['profile_id'] : null;
        $accId = isset($row['access_id']) && (int) $row['access_id'] > 0 ? (int) $row['access_id'] : null;
        $mode = trim((string) ($row['ownership_mode'] ?? 'ephemeral_token'));

        return [
            'bound_user_id'  => 0,
            'profile_id'     => $profId ?? self::PROFILE_STOREFRONT_GUEST,
            'access_id'      => $accId ?? 2,
            'ownership_mode' => $mode !== '' ? $mode : 'ephemeral_token',
        ];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function resolveActorIdentityTuple(?int $customerId): array
    {
        if ($customerId === null || $customerId <= 0) {
            $guest = $this->resolveGuestApiAccountBinding();

            return [$guest['bound_user_id'], $guest['profile_id'], $guest['access_id']];
        }

        [$prof, $acc] = $this->bindingRepository !== null
            ? $this->bindingRepository->findShopUserProfileAndAccess($customerId, self::PROFILE_STOREFRONT_CUSTOMER)
            : [self::PROFILE_STOREFRONT_CUSTOMER, 2];

        return [$customerId, $prof, $acc];
    }
}
