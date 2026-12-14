<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates that authenticated identity (API key or session user) is bound to the target tier.
 *
 * Implements OWASP ASVS 5 and NIST SP 800-63B cross-tier identity isolation.
 *
 * @package App\Core\Api\Middleware
 */
class IdentityTierBindingGuard
{
    /**
     * Validates whether authenticated request identity is authorized for the target tier.
     *
     * @param AppTier                $targetTier Target endpoint tier.
     * @param ServerRequestInterface $request    Incoming authenticated request.
     * @return bool True if identity binding is valid.
     */
    public function isIdentityBoundToTier(AppTier $targetTier, ServerRequestInterface $request): bool
    {
        $issuerDecision = $this->evaluateIssuerTierAttribute($targetTier, $request->getAttribute('issuer_tier'));
        if ($issuerDecision !== null) {
            return $issuerDecision;
        }

        $apiKey = $request->getAttribute('api_key');
        if ($apiKey instanceof ApiKey) {
            return $this->validateApiKeyTier($targetTier, $apiKey);
        }

        return $this->evaluateActorOrSessionBinding($targetTier, $request);
    }

    private function evaluateIssuerTierAttribute(AppTier $targetTier, mixed $issuerTier): ?bool
    {
        if ($issuerTier instanceof AppTier) {
            return $issuerTier->isControlPlane() || $issuerTier === $targetTier;
        }
        if (is_string($issuerTier) && trim($issuerTier) !== '') {
            $resolvedIssuer = AppTier::tryFrom($issuerTier) ?? AppTier::tryFromProfile($issuerTier);

            return $resolvedIssuer !== null && ($resolvedIssuer->isControlPlane() || $resolvedIssuer === $targetTier);
        }

        return null;
    }

    private function evaluateActorOrSessionBinding(AppTier $targetTier, ServerRequestInterface $request): bool
    {
        $actorTierId = $request->getAttribute('actor_tier_id');
        if ($actorTierId !== null) {
            return is_numeric($actorTierId)
                && (int) $actorTierId > 0
                && $this->validateActorTier($targetTier, (int) $actorTierId);
        }

        return $request->getAttribute('auth_type') === null;
    }

    private function validateActorTier(AppTier $targetTier, int $actorTierId): bool
    {
        $actorTier = AppTier::tryFromTierId($actorTierId);
        if ($actorTier === null) {
            return false;
        }

        return $actorTier->isControlPlane() || $actorTier === $targetTier;
    }

    /**
     * Validates API key tier binding.
     */
    private function validateApiKeyTier(AppTier $targetTier, ApiKey $apiKey): bool
    {
        if (isset($apiKey->tierId) && is_numeric($apiKey->tierId)) {
            $keyTier = AppTier::tryFromTierId((int) $apiKey->tierId);
            if ($keyTier !== null) {
                if ($keyTier->isControlPlane()) {
                    return true;
                }
                return $keyTier === $targetTier;
            }
        }

        return false;
    }
}
