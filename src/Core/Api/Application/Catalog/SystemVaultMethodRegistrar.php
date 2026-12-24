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
 * Registers System-Plane On-Demand Vault Endpoints (`/api/v1/system/vault/*`) into `ApiMethodCatalog`
 * to maintain strict 1:1 OpenAPI 3.1 parity (`openapi_contract_guard.js`).
 *
 * @package App\Core\Api\Application\Catalog
 */
final class SystemVaultMethodRegistrar
{
    /** @param list<AppTier> $allTiers */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $persistentTiers = array_values(array_filter(
            $allTiers,
            static fn(AppTier $tier): bool => !$tier->isControlPlane()
        ));
        $specs = [
            ['system.vault.query', 'POST', '/api/v1/system/vault/query'],
            ['system.vault.verify_grant', 'POST', '/api/v1/system/vault/verify-grant'],
            ['system.vault.public_faq', 'GET', '/api/v1/system/vault/public-faq'],
        ];
        foreach ($specs as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                methodCode:    $code,
                httpMethod:    $verb,
                routePattern:  $path,
                moduleName:    'System',
                requiredScope: 'system',
                accessLevel:   ApiAccessLevel::Authenticated,
                allowedTiers:  $persistentTiers,
                isPanelOnly:   false,
                apiPlane:      ApiPlane::System,
            ));
        }
    }
}
