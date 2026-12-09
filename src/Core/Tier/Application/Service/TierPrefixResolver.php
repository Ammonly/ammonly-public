<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Service orchestrating dynamic resolution of tier context and database table prefixes
 * from `*_core_module_records` metadata and request host/profile configuration.
 */
final class TierPrefixResolver implements TierPrefixResolverInterface
{
    private AppTier $defaultTier;

    public function __construct(
        ?AppTier $defaultTier = null,
        private readonly ?PDO $pdo = null
    ) {
        $this->defaultTier = $defaultTier ?? AppTier::from('panel');
    }

    /**
     * Returns the given prefix when it names a registered tier; otherwise the prefix of the active tier
     * (request host, environment or profile), falling back to the panel tier.
     */
    public static function explicitOrActive(?string $prefix): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix($candidate)) {
            return $candidate;
        }
        $active = trim((new self())->resolvePrefix());

        return TierRegistry::isValidPrefix($active) ? $active : AppTier::panel()->prefix();
    }

    public function setDefaultTier(AppTier $tier): void
    {
        $this->defaultTier = $tier;
    }

    /** {@inheritdoc} */
    public function resolveTier(?string $context = null): AppTier
    {
        if ($context !== null && trim($context) !== '') {
            $tier = $this->resolveTierFromContext(trim($context));
            if ($tier !== null) {
                return $tier;
            }
        }

        return $this->resolveTierFromEnvironment() ?? $this->defaultTier;
    }

    /** {@inheritdoc} */
    public function resolvePrefix(?string $context = null): string
    {
        if ($context === null || trim($context) === '') {
            return $this->resolveTier(null)->prefix();
        }

        $clean = strtolower(trim($context));
        $byPrefix = AppTier::tryFromPrefix($clean) ?? AppTier::tryFromProfile($clean);

        return $byPrefix !== null ? $byPrefix->prefix() : $this->resolveTier($context)->prefix();
    }

    /** {@inheritdoc} */
    public function table(string $tableName, ?string $context = null): string
    {
        $clean = trim($tableName);
        $prefix = $this->resolvePrefix($context);
        if (TierRegistry::extractTablePrefix($clean) !== null) {
            return TierRegistry::replaceTablePrefix($clean, $prefix);
        }

        return $prefix . $clean;
    }

    /** {@inheritdoc} */
    public function findModuleTier(string $moduleName): ?AppTier
    {
        $clean = strtolower(trim($moduleName));
        if ($clean === '') {
            return null;
        }
        $leading = TierRegistry::extractTablePrefix($clean);
        $byPrefix = $leading !== null ? AppTier::tryFromPrefix($leading) : null;

        return $byPrefix ?? $this->resolveTierFromModuleName($clean);
    }

    /** {@inheritdoc} */
    public function usersTable(?string $context = null): string
    {
        return $this->resolveTier($context)->usersTable();
    }

    private function resolveTierFromContext(string $context): ?AppTier
    {
        $clean = strtolower($context);
        if (str_contains($clean, '/')) {
            return $this->resolveTierFromPathContext($clean);
        }

        return $this->resolveTierFromAlias($clean) ?? $this->resolveTierFromModuleName($clean);
    }

    private function resolveTierFromPathContext(string $clean): ?AppTier
    {
        $normalized = '/' . ltrim($clean, '/');
        if (str_starts_with($normalized, '/api/v1/')) {
            $normalized = '/' . substr($normalized, strlen('/api/v1/'));
        }
        $segments = explode('/', ltrim($normalized, '/'), 2);
        $firstSegment = $segments[0] ?? '';
        $canonical = $firstSegment !== '' ? AppTier::tryFrom($firstSegment) : null;
        if ($canonical !== null || $firstSegment === '') {
            return $canonical;
        }

        return array_find(AppTier::cases(), static fn(AppTier $t): bool => $t->folderName() === $firstSegment);
    }

    private function resolveTierFromAlias(string $clean): ?AppTier
    {
        return AppTier::tryFrom($clean) ?? AppTier::tryFromPrefix($clean) ?? AppTier::tryFromProfile($clean);
    }

    private function resolveTierFromModuleName(string $clean): ?AppTier
    {
        $leading = TierRegistry::extractTablePrefix($clean);
        if ($leading !== null && !str_contains(substr($clean, strlen($leading)), 'mod_')) {
            $byLeading = AppTier::tryFromPrefix($leading);
            if ($byLeading !== null) {
                return $byLeading;
            }
        }
        if ($leading !== null) {
            return AppTier::tryFromPrefix($leading);
        }

        $cleanMod = preg_replace('/^mod_/', '', $clean) ?? $clean;
        $cleanMod = preg_replace('/_records$/', '', $cleanMod) ?? $cleanMod;

        return SqlModuleCatalogReader::findModuleTier($cleanMod, $this->pdo);
    }

    private function resolveTierFromEnvironment(): ?AppTier
    {
        $profileTier = $this->resolveTierFromProfileConfig();
        if ($profileTier !== null) {
            return $profileTier;
        }

        $host = ClientIpResolver::fromEnvironment()->resolveServerHost($_SERVER);
        if ($host !== '' && (new TrustedDomainService())->isHostTrusted($host)) {
            $hostTier = AppTier::tryFromHost($host);
            if ($hostTier !== null) {
                return $hostTier;
            }
        }

        return null;
    }

    private function resolveTierFromProfileConfig(): ?AppTier
    {
        if (defined('AMMONLY_APP_PROFILE')) {
            $profileTier = AppTier::tryFromProfile((string) AMMONLY_APP_PROFILE);
            if ($profileTier !== null) {
                return $profileTier;
            }
        }

        $envProfile = $_SERVER['AMMONLY_APP_PROFILE']
            ?? ($_ENV['AMMONLY_APP_PROFILE']
            ?? (getenv('AMMONLY_APP_PROFILE') ?: (getenv('APP_PROFILE') ?: null)));

        if ($envProfile !== null && is_string($envProfile) && trim($envProfile) !== '') {
            return AppTier::tryFromProfile(trim($envProfile));
        }

        return null;
    }
}
