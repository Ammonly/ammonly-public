<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable domain value object representing per-tier, per-module ownership field toggles
 * (`owner`, `co_owners`, `shared_with`) managed in `/system/sharing` (#245).
 *
 * @package App\Core\Sharing\Domain\Model
 */
final readonly class SharingFieldPolicy
{
    public const array GOVERNED_FIELDS = ['owner', 'co_owners', 'shared_with'];

    /** @var list<string> Internal back-office modules never shared with external guest/portal emails by default. */
    public const array INTERNAL_ONLY_MODULES = [
        'warehouses', 'goods_receipts', 'goods_issues', 'internal_receipts',
        'internal_issues', 'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in',
        'purchase_orders',
    ];

    public function __construct(
        public int $tierId,
        public int $moduleId,
        public string $moduleName,
        public bool $enableOwner = true,
        public bool $enableCoOwners = true,
        public bool $enableSharedWith = true,
    ) {
    }

    public static function defaultForTier(int $tierId, string $moduleName, int $moduleId = 0): self
    {
        $allowExternalEmails = !self::isInternalOnlyModule($moduleName);
        $tier = AppTier::tryFromTierId($tierId);
        if ($tier !== null && $tier->isControlPlane()) {
            return new self($tierId, $moduleId, $moduleName, true, true, false);
        }
        $isPublicOrCompanyScoped = $tier !== null && (
            $tier->descriptor()->exposesGuestPlane()
            || $tier->hasCapability('company_isolation')
        );
        if ($isPublicOrCompanyScoped) {
            return new self($tierId, $moduleId, $moduleName, true, false, $allowExternalEmails);
        }

        return new self($tierId, $moduleId, $moduleName, true, true, $allowExternalEmails);
    }

    public static function isInternalOnlyModule(string $moduleName): bool
    {
        return in_array(strtolower(trim($moduleName)), self::INTERNAL_ONLY_MODULES, true);
    }

    public static function allEnabled(int $tierId, string $moduleName, int $moduleId = 0): self
    {
        return new self($tierId, $moduleId, $moduleName, true, true, true);
    }

    public static function isGovernedField(string $fieldKey): bool
    {
        return in_array($fieldKey, self::GOVERNED_FIELDS, true);
    }

    public function isFieldEnabled(string $fieldKey): bool
    {
        return match ($fieldKey) {
            'owner', 'owner_id' => $this->enableOwner,
            'co_owners'         => $this->enableCoOwners,
            'shared_with'       => $this->enableSharedWith,
            default             => true,
        };
    }

    public function hasAnyEnabled(): bool
    {
        return $this->enableOwner || $this->enableCoOwners || $this->enableSharedWith;
    }

    #[\NoDiscard]
    public function withFieldToggled(string $fieldKey, bool $enabled): self
    {
        return new self(
            tierId:           $this->tierId,
            moduleId:         $this->moduleId,
            moduleName:       $this->moduleName,
            enableOwner:      $fieldKey === 'owner' ? $enabled : $this->enableOwner,
            enableCoOwners:   $fieldKey === 'co_owners' ? $enabled : $this->enableCoOwners,
            enableSharedWith: $fieldKey === 'shared_with' ? $enabled : $this->enableSharedWith,
        );
    }

    /**
     * @return array{
     *     tier_id: int,
     *     module_id: int,
     *     module_name: string,
     *     enable_owner: bool,
     *     enable_co_owners: bool,
     *     enable_shared_with: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'tier_id'            => $this->tierId,
            'module_id'          => $this->moduleId,
            'module_name'        => $this->moduleName,
            'enable_owner'       => $this->enableOwner,
            'enable_co_owners'   => $this->enableCoOwners,
            'enable_shared_with' => $this->enableSharedWith,
        ];
    }
}
