<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Registers TinyASR 1-Click admin, System-Plane S2S sync, and Guest-Plane pack endpoints
 * into `ApiMethodCatalog` (`0` undocumented routes, `0` ghost paths).
 *
 * @package App\Core\Api\Application\Catalog
 */
final class TinyAsrMethodRegistrar
{
    /** @param list<AppTier> $allTiers */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $subordinateTiers = array_values(array_filter(
            $allTiers,
            static fn(AppTier $tier): bool => !$tier->isControlPlane()
        ));

        $catalog->register(new ApiMethodDefinition(
            methodCode:    'system.asr.sync_pack',
            httpMethod:    'POST',
            routePattern:  '/api/v1/system/asr/sync-pack',
            moduleName:    'System',
            requiredScope: 'system',
            accessLevel:   ApiAccessLevel::Authenticated,
            allowedTiers:  $subordinateTiers !== [] ? $subordinateTiers : $allTiers,
            isPanelOnly:   false,
            apiPlane:      ApiPlane::System,
        ));

        $catalog->register(new ApiMethodDefinition(
            methodCode:   'guest.asr.pack',
            httpMethod:   'GET',
            routePattern: '/api/v1/guest/asr/packs/{fileName}',
            moduleName:   'Guest',
            accessLevel:  ApiAccessLevel::Public,
            allowedTiers: $allTiers,
            apiPlane:     ApiPlane::Guest,
        ));

        $adminSpecs = [
            ['integrations.asr.status', 'GET', '/api/v1/integrations/{id}/asr-status'],
            ['integrations.asr.config', 'PUT', '/api/v1/integrations/{id}/asr-config'],
            ['integrations.asr.packs_install', 'POST', '/api/v1/integrations/{id}/asr-packs/install'],
            ['integrations.asr.packs_upload', 'POST', '/api/v1/integrations/{id}/asr-packs/upload-chunk'],
            ['integrations.asr.packs_delete', 'DELETE', '/api/v1/integrations/{id}/asr-packs/{fileName}'],
        ];
        foreach ($adminSpecs as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                methodCode:   $code,
                httpMethod:   $verb,
                routePattern: $path,
                moduleName:   'Core',
                accessLevel:  ApiAccessLevel::Authenticated,
                allowedTiers: $allTiers,
            ));
        }
    }
}
