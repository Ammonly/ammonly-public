<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Catalog\ApiMethodCatalog;
use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Service orchestrating tier-based API method authorization and module boundary enforcement.
 *
 * @package App\Core\Api\Application\Service
 */
class TierApiAuthorizationService
{
    /**
     * TierApiAuthorizationService constructor.
     *
     * @param ApiMethodCatalog     $catalog     Registered API method catalog.
     * @param EngineModuleTierGuard $moduleGuard Module-level tier authorization guard.
     */
    public function __construct(
        private readonly ApiMethodCatalog $catalog,
        private readonly EngineModuleTierGuard $moduleGuard
    ) {
    }

    /**
     * Authorizes request against method catalog and tier boundaries.
     *
     * @param AppTier     $tier           Target tier.
     * @param string      $httpMethod     HTTP verb.
     * @param string      $normalizedPath Normalized endpoint path.
     * @param array|null  $grantedScopes  Optional list of scopes granted to caller.
     * @return TierApiAuthResult Authorization decision result.
     */
    public function authorize(
        AppTier $tier,
        string $httpMethod,
        string $normalizedPath,
        ?array $grantedScopes = null,
        ?AppTier $issuerTier = null,
        ?AppTier $managedTier = null,
    ): TierApiAuthResult {
        $definition = $this->catalog->match($httpMethod, $normalizedPath);

        // Unknown endpoint: fail closed with 404
        if ($definition === null) {
            return TierApiAuthResult::forbidden(
                'API_METHOD_UNKNOWN',
                sprintf('Endpoint [%s %s] is not registered.', strtoupper($httpMethod), $normalizedPath),
                404
            );
        }

        $accessError = $this->checkTierAndModuleAccess($definition, $tier, $normalizedPath, $issuerTier, $managedTier)
            ?? $this->checkGrantedScopes($definition, $grantedScopes, $issuerTier);
        if ($accessError !== null) {
            return $accessError;
        }

        return TierApiAuthResult::ok($definition);
    }

    /**
     * @param array<int, mixed>|null $grantedScopes
     */
    private function checkGrantedScopes(
        ApiMethodDefinition $definition,
        ?array $grantedScopes,
        ?AppTier $issuerTier = null,
    ): ?TierApiAuthResult {
        if ($grantedScopes === null || $definition->accessLevel === ApiAccessLevel::Public) {
            return null;
        }

        $acceptedScopes = $definition->acceptedScopes();
        if ($issuerTier !== null && $issuerTier->isControlPlane()) {
            $isRead = in_array(strtoupper($definition->httpMethod), ['GET', 'HEAD', 'OPTIONS'], true);
            $acceptedScopes[] = $isRead ? 'cluster:read' : 'cluster:write';
        }
        foreach ($grantedScopes as $granted) {
            if (is_string($granted) && in_array($granted, $acceptedScopes, true)) {
                return null;
            }
        }

        return TierApiAuthResult::forbidden(
            'INSUFFICIENT_SCOPE',
            sprintf('Missing required API scope [%s].', $definition->effectiveRequiredScope()),
            403
        );
    }

    private function checkTierAndModuleAccess(
        ApiMethodDefinition $definition,
        AppTier $tier,
        string $normalizedPath,
        ?AppTier $issuerTier = null,
        ?AppTier $managedTier = null,
    ): ?TierApiAuthResult {
        $managed = ($managedTier !== null && $tier->isControlPlane() && $managedTier !== $tier) ? $managedTier : null;
        if (!$this->isMethodPermitted($definition, $tier, $issuerTier, $managed)) {
            return TierApiAuthResult::forbidden(
                'TIER_METHOD_FORBIDDEN',
                sprintf('Method [%s] is not authorized for tier [%s].', $definition->methodCode, $tier->value),
                $definition->isPanelOnly ? 404 : 403
            );
        }

        $modName = $definition->isModuleScoped ? $this->moduleGuard->extractModuleNameFromPath($normalizedPath) : null;
        if ($modName !== null && !$this->isModulePermitted($modName, $tier, $issuerTier, $managed)) {
            return TierApiAuthResult::forbidden(
                'TIER_MODULE_FORBIDDEN',
                sprintf('Module [%s] is not accessible in tier [%s].', $modName, $tier->value),
                403
            );
        }

        return null;
    }

    private function isMethodPermitted(
        ApiMethodDefinition $definition,
        AppTier $tier,
        ?AppTier $issuerTier,
        ?AppTier $managedTier,
    ): bool {
        if ($definition->isAllowedForTier($tier)) {
            return true;
        }
        if ($issuerTier !== null && $issuerTier->isControlPlane() && $definition->isAllowedForTier($issuerTier)) {
            return true;
        }

        return $managedTier !== null && $definition->isAllowedForTier($managedTier);
    }

    private function isModulePermitted(
        string $moduleName,
        AppTier $tier,
        ?AppTier $issuerTier,
        ?AppTier $managedTier,
    ): bool {
        $allowedOnPrimary = $issuerTier !== null
            ? $this->moduleGuard->isModuleAllowedForTier($tier, $moduleName, $issuerTier)
            : $this->moduleGuard->isModuleAllowedForTier($tier, $moduleName);

        return $allowedOnPrimary
            || ($managedTier !== null && $this->moduleGuard->isModuleAllowedForTier($managedTier, $moduleName, $tier));
    }
}
