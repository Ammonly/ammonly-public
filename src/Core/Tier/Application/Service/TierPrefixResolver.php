<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Service orchestrating dynamic resolution of tier context and database table prefixes
 * from `*_core_module_records` metadata and request host/profile configuration.
 */
final class TierPrefixResolver implements TierPrefixResolverInterface
{
    public function __construct(
        private AppTier $defaultTier = AppTier::Panel,
        private readonly ?PDO $pdo = null
    ) {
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

        return match ($clean) {
            'panel', 'p_', 'p' => AppTier::PREFIX_PANEL,
            'helpdesk', 'h_', 'h' => AppTier::PREFIX_HELPDESK,
            'crm', 'c_', 'c' => AppTier::PREFIX_CRM,
            'shop', 's_', 's' => AppTier::PREFIX_SHOP,
            default => $this->resolveTier($context)->prefix(),
        };
    }

    /** {@inheritdoc} */
    public function table(string $tableName, ?string $context = null): string
    {
        $clean = trim($tableName);
        if (preg_match('/^[phcs]_/', $clean) === 1) {
            $prefix = $this->resolvePrefix($context);

            return preg_replace('/^[phcs]_/', $prefix, $clean) ?? $clean;
        }

        return $this->resolvePrefix($context) . $clean;
    }

    /** {@inheritdoc} */
    public function findModuleTier(string $moduleName): ?AppTier
    {
        $clean = strtolower(trim($moduleName));
        if ($clean === '') {
            return null;
        }

        $byPrefix = match (substr($clean, 0, 2)) {
            'p_'    => AppTier::Panel,
            'h_'    => AppTier::Helpdesk,
            'c_'    => AppTier::Crm,
            's_'    => AppTier::Shop,
            default => null,
        };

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

        return AppTier::tryFrom($firstSegment) ?? AppTier::tryFromProfile($firstSegment);
    }

    private function resolveTierFromAlias(string $clean): ?AppTier
    {
        return match (true) {
            in_array($clean, ['panel', 'p', AppTier::PREFIX_PANEL], true) => AppTier::Panel,
            in_array($clean, ['helpdesk', 'h', AppTier::PREFIX_HELPDESK], true) => AppTier::Helpdesk,
            in_array($clean, ['crm', 'c', AppTier::PREFIX_CRM], true) => AppTier::Crm,
            in_array($clean, ['shop', 's', AppTier::PREFIX_SHOP], true) => AppTier::Shop,
            default => null,
        };
    }

    private function resolveTierFromModuleName(string $clean): ?AppTier
    {
        if (preg_match('/^([phcs])_/', $clean, $matches) === 1) {
            return AppTier::tryFromPrefix($matches[1]);
        }

        $cleanMod = preg_replace('/^(p_|h_|c_|s_)(mod_)?/', '', $clean) ?? $clean;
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
