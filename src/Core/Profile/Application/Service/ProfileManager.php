<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Profile\Domain\Repository\ProfileRegistryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Profile Manager Application Service.
 *
 * Coordinates active profile detection, DI container configuration loading, and template path resolution.
 *
 * @package App\Core\Profile\Application\Service
 */
final readonly class ProfileManager
{
    private string $prefix;
    private TrustedDomainService $trustedDomainService;

    /**
     * ProfileManager constructor.
     *
     * @param ProfileRegistryInterface  $registry             Registry of available profiles.
     * @param PDO|null                  $pdo                  Optional database connection for setting resolution.
     * @param string|null               $prefix               Database table prefix.
     * @param TrustedDomainService|null $trustedDomainService Trusted domain validator for Host header checks.
     */
    public function __construct(
        private ProfileRegistryInterface $registry,
        private ?PDO $pdo = null,
        ?string $prefix = null,
        ?TrustedDomainService $trustedDomainService = null
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    /**
     * Resolves the active application profile.
     *
     * Priority:
     * 1. Environment / Server variable `APP_PROFILE`
     * 2. Database setting `app_profile` or `app_name`
     * 3. Default fallback: 'panel'
     *
     * @return Profile Active profile instance.
     */
    public function resolveActiveProfile(): Profile
    {
        $candidate = $this->resolveCandidateProfile();
        if ($candidate !== null) {
            return $candidate;
        }

        return new Profile(
            name: 'panel',
            label: 'Panel',
            basePath: '',
            sqlPath: '',
            configPath: '',
            viewsPath: '',
            srcPath: ''
        );
    }

    private function resolveCandidateProfile(): ?Profile
    {
        $fromEnv = $this->resolveFromConstantOrEnv();
        if ($fromEnv !== null) {
            return $fromEnv;
        }

        $detectedName = $this->detectProfileFromHostOrPath();
        $detectedProfile = $detectedName !== null ? $this->registry->get($detectedName) : null;

        return $detectedProfile
            ?? $this->resolveFromDatabase()
            ?? $this->registry->get('panel');
    }

    private function resolveFromConstantOrEnv(): ?Profile
    {
        if (defined('AMMONLY_APP_PROFILE')) {
            $constProfile = (string) constant('AMMONLY_APP_PROFILE');
            if ($constProfile !== '') {
                $prof = $this->registry->get($constProfile);
                if ($prof !== null) {
                    return $prof;
                }
            }
        }

        $envProfile = $_SERVER['AMMONLY_APP_PROFILE']
            ?? ($_ENV['AMMONLY_APP_PROFILE']
            ?? (getenv('AMMONLY_APP_PROFILE')
            ?: ($_SERVER['APP_PROFILE'] ?? ($_ENV['APP_PROFILE'] ?? (getenv('APP_PROFILE') ?: null)))));

        if (is_string($envProfile) && trim($envProfile) !== '') {
            return $this->registry->get(trim($envProfile));
        }

        return null;
    }

    private function detectProfileFromHostOrPath(): ?string
    {
        $fromUri = $this->detectProfileFromUri();
        if ($fromUri !== null) {
            return $fromUri;
        }

        return $this->detectProfileFromHost();
    }

    private function detectProfileFromUri(): ?string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $pathOnly = explode('?', explode('#', $uri, 2)[0], 2)[0];
        foreach (TierRegistry::all() as $slug => $desc) {
            $pfx = '/' . $desc->folderName;
            $apiPfx = '/api/v1/' . $desc->folderName;
            if (
                $pathOnly === $pfx
                || str_starts_with($pathOnly, $pfx . '/')
                || $pathOnly === $apiPfx
                || str_starts_with($pathOnly, $apiPfx . '/')
            ) {
                return $slug;
            }
        }

        return null;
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
            ? 'panel'
            : null;
    }

    /**
     * Attempts to resolve profile from database settings.
     */
    private function resolveFromDatabase(): ?Profile
    {
        if ($this->pdo === null) {
            return null;
        }
        $resolved = null;
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM `{$this->prefix}core_settings_records` " .
                "WHERE `setting_key` IN ('app_profile', 'app_name')"
            );
            $stmt->execute();
            /** @var array<string, string> $settings */
            $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            if (!empty($settings['app_profile'])) {
                $resolved = $this->registry->get($settings['app_profile']);
            }
            if (
                $resolved === null
                && !empty($settings['app_name'])
                && stripos($settings['app_name'], 'crm') !== false
            ) {
                $resolved = $this->registry->get('crm');
            }
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }
        return $resolved;
    }

    /**
     * Loads DI container definitions for the active profile.
     *
     * @param Profile $profile Profile instance.
     * @return array<string, mixed> Profile DI definitions.
     */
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

    /**
     * Loads parameters configuration for the active profile.
     *
     * @param Profile $profile Profile instance.
     * @return array<string, mixed> Profile parameters.
     */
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
