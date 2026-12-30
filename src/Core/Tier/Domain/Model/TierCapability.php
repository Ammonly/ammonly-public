<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Orthogonal, composable functional capabilities that can be activated on any architectural tier (`t1_..tN_`).
 *
 * Eliminates monolithic tier-name coupling so any tier (`workspace` intranet, `cms` storefront,
 * or custom `t4_+` B2B/partner/service portal) activates only the exact capabilities it needs.
 */
enum TierCapability: string
{
    case ControlPlane = 'control_plane';
    case MultiTierManagement = 'multi_tier_management';
    case Workload = 'workload';
    case CompanyIsolation = 'company_isolation';

    /** Allows unauthenticated HTTP guest access to routes/records with `view_access IN ('guest', 'guest_only')`. */
    case GuestAccess = 'guest_access';

    /** Enables public self-registration, e-mail verification, and password reset on `{prefix}mod_users`. */
    case PublicRegistration = 'public_registration';

    /** Enables hierarchical pages, categories, editorial views, menus, layout widget positions, forms, and SEO. */
    case ContentPublishing = 'content_publishing';

    /** Enables product/service catalog (`is_for_sale = 1`), variants, reviews, wishlist, cart, tax, and checkout. */
    case CommerceStorefront = 'commerce_storefront';

    /** Enables verified B2B corporate membership, multi-company scopes, contract pricing, trade credit, and RFQ. */
    case B2bCommerce = 'b2b_commerce';

    /** Enables `/{tier}/account/*` self-service portal (orders, KSeF invoices, tickets, SLA, assets, slots). */
    case SelfServicePortal = 'self_service_portal';

    /** Enables stateless signed share links (`/{tier}/s/{envelope}`) with optional password & sandboxed downloads. */
    case SharedGrants = 'shared_grants';

    /**
     * Returns all 7 composable web/content/commerce/portal feature capability slugs.
     *
     * @return list<string>
     */
    public static function allWebFeatureValues(): array
    {
        return [
            self::GuestAccess->value,
            self::PublicRegistration->value,
            self::ContentPublishing->value,
            self::CommerceStorefront->value,
            self::B2bCommerce->value,
            self::SelfServicePortal->value,
            self::SharedGrants->value,
        ];
    }

    /**
     * Expands preset defaults and bundle aliases (`cms`, `on_demand`, `guest_portal`) into atomic capability slugs.
     *
     * @param list<string> $rawCapabilities
     * @return list<string>
     */
    public static function expandCapabilities(string $preset, array $rawCapabilities): array
    {
        $hasCmsBundle = $preset === 'cms' || in_array('cms', $rawCapabilities, true);
        $defaults = match (true) {
            $preset === 'control_plane' => [self::ControlPlane->value, self::MultiTierManagement->value],
            $hasCmsBundle               => [self::Workload->value, 'cms', ...self::allWebFeatureValues()],
            default                     => [self::Workload->value],
        };
        $expanded = [...$defaults, ...$rawCapabilities];
        if (in_array('guest_portal', $rawCapabilities, true)) {
            $expanded[] = self::GuestAccess->value;
        }
        if (in_array('on_demand', $rawCapabilities, true)) {
            $expanded[] = self::SharedGrants->value;
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Checks whether the given tier or descriptor declares at least one web/content/commerce/portal capability.
     */
    public static function hasAnyWebFeature(AppTier|TierDescriptor|null $target): bool
    {
        if ($target === null) {
            return false;
        }

        return array_any(
            self::allWebFeatureValues(),
            static fn(string $cap): bool => $target->hasCapability($cap)
        );
    }
}
