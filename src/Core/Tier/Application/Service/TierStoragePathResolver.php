<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enterprise Service resolving tier-isolated storage, session, and cache directories.
 *
 * Guarantees physical file separation across Platform, Tenant, and User tiers,
 * preventing cross-tier template collisions, translation overwrites, and unisolated asset storage.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class TierStoragePathResolver implements TierStoragePathResolverInterface
{
    private TierPrefixResolverInterface $tierPrefixResolver;

    /**
     * TierStoragePathResolver constructor.
     *
     * @param TierPrefixResolverInterface|null $tierPrefixResolver Optional custom tier prefix resolver.
     * @param SettingsRepositoryInterface|null $settingsRepo Optional system settings repository for path overrides.
     */
    public function __construct(
        ?TierPrefixResolverInterface $tierPrefixResolver = null,
        private ?SettingsRepositoryInterface $settingsRepo = null
    ) {
        $this->tierPrefixResolver = $tierPrefixResolver ?? new TierPrefixResolver();
    }

    /**
     * {@inheritdoc}
     */
    public function resolveTier(?string $context = null): AppTier
    {
        return $this->tierPrefixResolver->resolveTier($context);
    }

    /**
     * {@inheritdoc}
     */
    public function getTwigCachePath(string $basePath, ?AppTier $tier = null, ?string $profile = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTierFromEnvironment($profile);
        $workerSeg = $this->resolveWorkerCacheSegment();

        return $this->normalizeBase($basePath) . '/storage/cache/twig/' . $workerSeg . $resolvedTier->value;
    }

    /**
     * {@inheritdoc}
     */
    public function getTranslationsCachePath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        $workerSeg = $this->resolveWorkerCacheSegment();

        return $this->normalizeBase($basePath) . '/storage/cache/translations/' . $workerSeg . $resolvedTier->value;
    }

    /**
     * {@inheritdoc}
     */
    public function getRuntimeCachePath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        $workerSeg = $this->resolveWorkerCacheSegment();

        return $this->normalizeBase($basePath) . '/storage/runtime/cache/' . $workerSeg . $resolvedTier->value;
    }

    private function resolveWorkerCacheSegment(): string
    {
        $raw = $_ENV['AMMONLY_TEST_WORKER']
            ?? ($_SERVER['AMMONLY_TEST_WORKER']
            ?? (getenv('AMMONLY_TEST_WORKER') ?: ''));
        if (!is_string($raw) || preg_match('/^[a-zA-Z0-9_-]{1,24}$/', $raw) !== 1) {
            return '';
        }

        return '_w_' . $raw . '/';
    }

    /**
     * {@inheritdoc}
     */
    public function getDocumentsPath(string $basePath, ?int $documentId = null, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        $base = $this->normalizeBase($basePath) . '/storage/documents/' . $resolvedTier->value;

        return $documentId !== null ? $base . '/' . $documentId : $base;
    }

    /**
     * {@inheritdoc}
     */
    public function getCommentsAttachmentPath(
        string $basePath,
        ?int $commentId = null,
        ?AppTier $tier = null
    ): string {
        $resolvedTier = $tier ?? $this->resolveTier();
        $base = $this->normalizeBase($basePath) . '/storage/comments/' . $resolvedTier->value;

        return $commentId !== null ? $base . '/' . $commentId : $base;
    }

    /**
     * {@inheritdoc}
     */
    public function getLogsPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        $normalizedBase = $this->normalizeBase($basePath);
        $sandboxRoot = $normalizedBase . '/storage/logs';
        $defaultPath = $sandboxRoot . '/' . $resolvedTier->value;

        $customPath = $this->resolveCustomLogsPath($resolvedTier);
        if ($customPath === '') {
            return $defaultPath;
        }

        return $this->resolveSandboxedLogDirectory($normalizedBase, $sandboxRoot, $customPath) ?? $defaultPath;
    }

    private function resolveCustomLogsPath(AppTier $tier): string
    {
        $fromSettings = $this->resolveCustomLogsPathFromSettings($tier);
        if ($fromSettings !== '') {
            return $fromSettings;
        }

        $envKey = 'AMMONLY_LOG_PATH_' . strtoupper($tier->value);
        $envVal = trim((string) ($_ENV[$envKey] ?? (getenv($envKey) ?: '')));
        if ($envVal !== '') {
            return $envVal;
        }

        $globalEnv = trim((string) ($_ENV['AMMONLY_LOG_PATH'] ?? (getenv('AMMONLY_LOG_PATH') ?: '')));

        return $globalEnv !== ''
            ? rtrim(str_replace('\\', '/', $globalEnv), '/') . '/' . $tier->value
            : '';
    }

    private function resolveCustomLogsPathFromSettings(AppTier $tier): string
    {
        if ($this->settingsRepo === null) {
            return '';
        }

        $tierKeys = ['debug.log_path.' . $tier->value, 'tier.' . $tier->value . '.log_path'];
        foreach ($tierKeys as $key) {
            $val = trim($this->settingsRepo->get($key, ''));
            if ($val !== '') {
                return $val;
            }
        }

        $globalVal = trim($this->settingsRepo->get('debug.log_path', ''));

        return $globalVal !== ''
            ? rtrim(str_replace('\\', '/', $globalVal), '/') . '/' . $tier->value
            : '';
    }

    /**
     * Enforces strict sandbox confinement inside {projectRoot}/storage/logs,
     * rejecting outside paths, null bytes, control chars, traversal segments, and symlinks.
     */
    private function resolveSandboxedLogDirectory(
        string $normalizedBase,
        string $sandboxRoot,
        string $customPath
    ): ?string {
        $clean = rtrim(str_replace('\\', '/', $customPath), '/');
        $segments = explode('/', $clean);
        $hasUnsafeInput = preg_match('/[\x00-\x1F\x7F]/', $customPath) === 1
            || $clean === ''
            || in_array('..', $segments, true)
            || in_array('.', $segments, true);
        if ($hasUnsafeInput) {
            return null;
        }

        $isAbsolute = str_starts_with($clean, '/') || preg_match('/^[a-zA-Z]:\//', $clean) === 1;
        $candidate = $isAbsolute ? $clean : $normalizedBase . '/' . ltrim($clean, '/');
        $withinSandbox = str_starts_with($candidate, $sandboxRoot . '/')
            && strlen($candidate) > strlen($sandboxRoot) + 1;

        return $withinSandbox && $this->isFreeOfSymlinksAndEscapes($normalizedBase, $sandboxRoot, $candidate)
            ? $candidate
            : null;
    }

    private function isFreeOfSymlinksAndEscapes(string $normalizedBase, string $sandboxRoot, string $candidate): bool
    {
        if ($this->hasSymlinkInChain($normalizedBase, $sandboxRoot, $candidate)) {
            return false;
        }

        $realSandbox = is_dir($sandboxRoot) ? realpath($sandboxRoot) : false;
        if ($realSandbox === false) {
            return true;
        }

        $probe = $candidate;
        while (!file_exists($probe) && strlen($probe) > strlen($sandboxRoot)) {
            $probe = dirname($probe);
        }

        $realProbe = file_exists($probe) ? realpath($probe) : false;
        $normalizedRealSandbox = rtrim(str_replace('\\', '/', $realSandbox), '/');
        $normalizedRealProbe = is_string($realProbe) ? rtrim(str_replace('\\', '/', $realProbe), '/') : '';

        return $normalizedRealProbe !== ''
            && ($normalizedRealProbe === $normalizedRealSandbox
                || str_starts_with($normalizedRealProbe, $normalizedRealSandbox . '/'));
    }

    private function hasSymlinkInChain(string $normalizedBase, string $sandboxRoot, string $candidate): bool
    {
        $relativeSubpath = substr($candidate, strlen($sandboxRoot) + 1);
        $prefixes = [$normalizedBase . '/storage', $sandboxRoot];
        $current = $sandboxRoot;
        foreach (explode('/', $relativeSubpath) as $part) {
            $current .= '/' . $part;
            $prefixes[] = $current;
        }

        foreach ($prefixes as $checkPath) {
            if (is_link($checkPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function getUploadsPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/uploads/' . $resolvedTier->value;
    }

    /**
     * {@inheritdoc}
     */
    public function getTierStorageRoot(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/' . $resolvedTier->value;
    }

    /**
     * {@inheritdoc}
     */
    public function getAvatarsPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/avatars/' . $resolvedTier->value;
    }

    /**
     * {@inheritdoc}
     */
    public function getTranslationOverridesPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/translations/overrides/' . $resolvedTier->value;
    }

    /**
     * Resolves tier-isolated directory for imported Twig shell templates (`storage/tiers/{tier}/templates`).
     */
    public function getImportedTemplatesPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/tiers/' . $resolvedTier->value . '/templates';
    }

    /**
     * Resolves tier-isolated directory for cloned custom Twig overrides (`storage/tiers/{tier}/custom_templates`).
     */
    public function getCustomTemplatesPath(string $basePath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($basePath) . '/storage/tiers/' . $resolvedTier->value . '/custom_templates';
    }

    /**
     * Resolves tier-isolated public path for imported template assets (`public/assets/tiers/{tier}/templates`).
     */
    public function getImportedTemplateAssetsPath(string $publicPath, ?AppTier $tier = null): string
    {
        $resolvedTier = $tier ?? $this->resolveTier();
        return $this->normalizeBase($publicPath) . '/assets/tiers/' . $resolvedTier->value . '/templates';
    }

    /**
     * Resolves tier specifically taking into account profile configuration, request path, or resolver fallback.
     */
    private function resolveTierFromEnvironment(?string $profile): AppTier
    {
        $fromProfile = $this->resolveTierFromProfileParam($profile);
        if ($fromProfile !== null) {
            return $fromProfile;
        }

        $uriPath = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($uriPath !== '' && $uriPath !== '/') {
            return AppTier::fromPath($uriPath);
        }

        return $this->resolveTier();
    }

    private function resolveTierFromProfileParam(?string $profile): ?AppTier
    {
        if ($profile !== null && trim($profile) !== '') {
            $fromExplicit = AppTier::tryFromProfile($profile);
            if ($fromExplicit !== null) {
                return $fromExplicit;
            }
        }

        if (defined('AMMONLY_APP_PROFILE')) {
            $fromConst = AppTier::tryFromProfile((string) AMMONLY_APP_PROFILE);
            if ($fromConst !== null) {
                return $fromConst;
            }
        }

        $envProfile = $_SERVER['AMMONLY_APP_PROFILE']
            ?? ($_ENV['AMMONLY_APP_PROFILE']
            ?? (getenv('AMMONLY_APP_PROFILE') ?: null));

        return is_string($envProfile) && trim($envProfile) !== ''
            ? AppTier::tryFromProfile($envProfile)
            : null;
    }

    /**
     * Normalizes base directory path removing trailing directory separators.
     */
    private function normalizeBase(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
