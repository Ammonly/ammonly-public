<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/**
 * Resolves tier-appropriate `ActorTokenSigner` instances (ASVS 5.0 V9.1).
 *
 * Ensures worker tiers (`helpdesk`, `crm`, `shop`) receive strictly public-key
 * verifiers (`canSign() === false`) while only `panel` holds the Ed25519 signing seed.
 *
 * @package App\Core\Security\Cryptography
 */
final class ActorTokenRuntimeFactory
{
    public static function createForTier(AppTier|string $tierOrProfile, ?string $rootDir = null): ActorTokenSigner
    {
        $tier = $tierOrProfile instanceof AppTier
            ? $tierOrProfile
            : AppTier::tryFromProfile($tierOrProfile);
        if ($tier === null) {
            throw ActorTokenConfigurationException::unknownTierProfile((string) $tierOrProfile);
        }

        $envPub = self::readEnv('AMMONLY_ACTOR_PUBLIC_KEY');
        $envPriv = self::readEnv('AMMONLY_ACTOR_PRIVATE_KEY');
        [$cfgPriv, $cfgPub] = self::readSecurityConfigKeys($rootDir);

        $pubKey = $envPub !== '' ? $envPub : $cfgPub;
        $privKey = $envPriv !== '' ? $envPriv : $cfgPriv;

        return $tier->isControlPlane()
            ? self::createPanelSigner($privKey, $pubKey)
            : self::createWorkerVerifier($tier, $pubKey);
    }

    private static function createPanelSigner(string $privKey, string $pubKey): ActorTokenSigner
    {
        if ($privKey !== '' && $pubKey !== '') {
            return ActorTokenSigner::forPanelKeypair($privKey, $pubKey);
        }
        if ($pubKey !== '') {
            return ActorTokenSigner::forPublicVerifier($pubKey);
        }

        return new ActorTokenSigner();
    }

    private static function createWorkerVerifier(AppTier $tier, string $pubKey): ActorTokenSigner
    {
        if ($pubKey !== '') {
            return ActorTokenSigner::forPublicVerifier($pubKey);
        }

        if (self::isProductionEnvironment()) {
            throw ActorTokenConfigurationException::missingWorkerPublicKey($tier->value);
        }

        $derivedPub = (new ActorTokenSigner())->exportPublicKeyBase64();

        return ActorTokenSigner::forPublicVerifier($derivedPub);
    }

    private static function isProductionEnvironment(): bool
    {
        $env = strtolower(self::readEnv('APP_ENV'));

        return $env === 'prod' || $env === 'production';
    }

    /** @return array{0: string, 1: string} */
    private static function readSecurityConfigKeys(?string $rootDir): array
    {
        $file = InstanceConfigPaths::securityFile($rootDir);
        if (!is_file($file)) {
            return ['', ''];
        }
        $loaded = (static fn(string $p): mixed => require $p)($file);
        if (!is_array($loaded)) {
            return ['', ''];
        }
        $priv = is_string($loaded['actor_private_key'] ?? null) ? trim($loaded['actor_private_key']) : '';
        $pub = is_string($loaded['actor_public_key'] ?? null) ? trim($loaded['actor_public_key']) : '';

        return [$priv, $pub];
    }

    private static function readEnv(string $name): string
    {
        $val = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($val) ? trim($val) : '';
    }
}
