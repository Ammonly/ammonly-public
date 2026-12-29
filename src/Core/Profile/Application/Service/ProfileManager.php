<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Profile\Domain\Repository\ProfileRegistryInterface;
use App\Core\Profile\Domain\Repository\ProfileSettingsRepositoryInterface;
use App\Core\Profile\Infrastructure\Repository\SqlProfileSettingsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Profile Manager Application Service delegating tier detection to `AppTier`, `TierRegistry`,
 * and `ProfileSettingsRepositoryInterface`.
 *
 * @package App\Core\Profile\Application\Service
 */
final readonly class ProfileManager
{
    private ?ProfileSettingsRepositoryInterface $settingsRepository;
    private string $prefix;
    private TrustedDomainService $trustedDomainService;

    public function __construct(
        private ProfileRegistryInterface $registry,
        PDO|ProfileSettingsRepositoryInterface|null $settingsSource = null,
        ?string $prefix = null,
        ?TrustedDomainService $trustedDomainService = null
    ) {
        $this->settingsRepository = match (true) {
            $settingsSource instanceof ProfileSettingsRepositoryInterface => $settingsSource,
            $settingsSource instanceof PDO => new SqlProfileSettingsRepository($settingsSource),
            default => null,
        };
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    public function resolveActiveProfile(): Profile
    {
        $candidate = $this->resolveCandidateProfile();
        if ($candidate !== null) {
            return $candidate;
        }
        $cp = AppTier::controlPlane();

        return new Profile(
            name: $cp->value,
            label: $cp->displayName(),
            basePath: '',
            sqlPath: '',
            configPath: '',
            viewsPath: '',
            srcPath: ''
        );
    }

    private function resolveCandidateProfile(): ?Profile
    {
        $fromEnv = $this->resolveFromConfiguredProfile();
        if ($fromEnv !== null) {
            return $fromEnv;
        }

        $detectedName = $this->detectProfileFromHostOrPath();
        $detectedProfile = $detectedName !== null ? $this->registry->get($detectedName) : null;

        return $detectedProfile
            ?? $this->resolveFromDatabase()
            ?? $this->registry->get(AppTier::controlPlane()->value);
    }

    private function resolveFromConfiguredProfile(): ?Profile
    {
        $rawCandidates = [];
        if (defined('AMMONLY_APP_PROFILE')) {
            $rawCandidates[] = (string) constant('AMMONLY_APP_PROFILE');
        }
        $rawCandidates[] = $_SERVER['AMMONLY_APP_PROFILE']
            ?? ($_ENV['AMMONLY_APP_PROFILE']
            ?? (getenv('AMMONLY_APP_PROFILE')
            ?: ($_SERVER['APP_PROFILE'] ?? ($_ENV['APP_PROFILE'] ?? (getenv('APP_PROFILE') ?: null)))));

        foreach ($rawCandidates as $raw) {
            if (is_string($raw) && trim($raw) !== '') {
                $prof = $this->registry->get(trim($raw));
                if ($prof !== null) {
                    return $prof;
                }
            }
        }

        return null;
    }

    private function detectProfileFromHostOrPath(): ?string
    {
        $fromUri = AppTier::tryFromRequestUri();
        if ($fromUri !== null) {
            return $fromUri->value;
        }

        return $this->detectProfileFromHost();
    }

    private function detectProfileFromHost(): ?string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        if ($host === '' || !$this->trustedDomainService->isHostTrusted($host)) {
            return null;
        }

        $hostWithoutPort = strtolower((string) preg_replace('/:\d+$/', '', $host));
        $fromTierHost = AppTier::tryFromHost($hostWithoutPort);
        if ($fromTierHost !== null) {
            return $fromTierHost->value;
        }

        return (str_starts_with($hostWithoutPort, 'test.')
            || in_array($hostWithoutPort, ['localhost', '127.0.0.1', '::1'], true))
            ? AppTier::controlPlane()->value
            : null;
    }

    private function resolveFromDatabase(): ?Profile
    {
        if ($this->settingsRepository === null) {
            return null;
        }
        $settings = $this->settingsRepository->readIdentitySettings($this->prefix);
        $resolved = !empty($settings['app_profile'])
            ? $this->registry->get($settings['app_profile'])
            : null;

        return ($resolved === null && !empty($settings['app_name']))
            ? $this->matchProfileFromAppName($settings['app_name'])
            : $resolved;
    }

    private function matchProfileFromAppName(string $appName): ?Profile
    {
        foreach (TierRegistry::all() as $desc) {
            if (stripos($appName, $desc->name) !== false || stripos($appName, $desc->displayName) !== false) {
                return $this->registry->get($desc->name);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function loadDiDefinitions(Profile $profile): array
    {
        if (!$profile->hasDiConfig()) {
            return [];
        }
        $diFile = $profile->configPath . '/di.php';
        /** @var mixed $definitions */
        $definitions = (static fn(string $f): mixed => require $f)($diFile);

        return is_array($definitions) ? $definitions : [];
    }

    /** @return array<string, mixed> */
    public function loadParameters(Profile $profile): array
    {
        if (!$profile->hasParamsConfig()) {
            return [];
        }
        $paramsFile = $profile->configPath . '/params.php';
        /** @var mixed $params */
        $params = (static fn(string $f): mixed => require $f)($paramsFile);

        return is_array($params) ? $params : [];
    }
}
