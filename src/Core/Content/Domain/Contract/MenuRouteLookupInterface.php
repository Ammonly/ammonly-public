<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic Menu Route Lookup contract (`{prefix}core_menu_records`) used by CMS hierarchy routers
 * and dynamic menu dispatchers on any tier.
 */
interface MenuRouteLookupInterface
{
    /** @param array<string, mixed> $visitorContext */
    public function resolveHomeMenuItem(string $languageCode, array $visitorContext = []): ?MenuRouteNodeInterface;

    /** @param array<string, mixed> $visitorContext */
    public function resolveByPathOrUrl(
        string $pathOrUrl,
        string $languageCode,
        array $visitorContext = []
    ): ?MenuRouteNodeInterface;

    /**
     * @param list<string>         $targetTypes
     * @param array<string, mixed> $visitorContext
     * @return list<MenuRouteNodeInterface>
     */
    public function listRoutesByTargetTypes(
        array $targetTypes,
        string $languageCode = '*',
        array $visitorContext = []
    ): array;
}
