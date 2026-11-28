<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Profile\Domain\Repository\ProfileRegistryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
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

        return match (true) {
            str_starts_with($uri, '/shop') || str_starts_with($uri, '/api/v1/shop') => 'shop',
            str_starts_with($uri, '/crm') || str_starts_with($uri, '/api/v1/crm') => 'crm',
            str_starts_with($uri, '/helpdesk') || str_starts_with($uri, '/api/v1/helpdesk') => 'helpdesk',
            str_starts_with($uri, '/panel') || str_starts_with($uri, '/api/v1/panel') => 'panel',
            default => null,
        };
    }

    private function detectProfileFromHost(): ?string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        if ($host === '' || !$this->trustedDomainService->isHostTrusted($host)) {
            return null;
        }

        $hostWithoutPort = strtolower((string) preg_replace('/:\d+$/', '', $host));

        return match (true) {
            str_starts_with($hostWithoutPort, 'shop.')
                || str_contains($hostWithoutPort, '.shop.') => 'shop',
            str_starts_with($hostWithoutPort, 'helpdesk.')
                || str_contains($hostWithoutPort, '.helpdesk.') => 'helpdesk',
            str_starts_with($hostWithoutPort, 'crm.') || str_contains($hostWithoutPort, '.crm.') => 'crm',
            str_starts_with($hostWithoutPort, 'panel.')
                || str_contains($hostWithoutPort, '.panel.')
                || str_starts_with($hostWithoutPort, 'test.')
                || in_array($hostWithoutPort, ['localhost', '127.0.0.1', '::1'], true) => 'panel',
            default => null,
        };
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
