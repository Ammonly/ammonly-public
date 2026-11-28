<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves tier- and actor-isolated private staging paths for tabular import files.
 *
 * Enforces `storage/runtime/imports/{tier}/{userId}/` sandboxing via SafeStoragePathResolver,
 * preventing cross-user and cross-tier file access through shared global temp directories.
 */
final readonly class ImportStagingPathResolver
{
    private string $baseImportsRoot;

    public function __construct(
        ?string $baseImportsRoot = null,
        private ?string $defaultTierCode = null
    ) {
        $this->baseImportsRoot = $baseImportsRoot !== null && trim($baseImportsRoot) !== ''
            ? rtrim($baseImportsRoot, '/\\')
            : dirname(__DIR__, 5) . '/storage/runtime/imports';
    }

    /**
     * Ensures and returns the actor's isolated staging directory (`{root}/{tier}/{userId}`).
     */
    public function resolveActorDirectory(PermissionContext $context): ?string
    {
        $realBase = ($context->isAuthenticated()
            && $context->actorUserId > 0
            && $this->ensureDirectory($this->baseImportsRoot))
            ? realpath($this->baseImportsRoot)
            : false;
        if ($realBase === false || !is_dir($realBase)) {
            return null;
        }

        $tierDir = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->resolveTierSegment($context);
        $actorDir = $tierDir . DIRECTORY_SEPARATOR . $context->actorUserId;
        if (is_link($tierDir) || is_link($actorDir) || !$this->ensureDirectory($actorDir)) {
            return null;
        }

        $realActorDir = realpath($actorDir);

        return ($realActorDir !== false
            && SafeStoragePathResolver::isWithinBoundary($realBase, $realActorDir))
            ? $realActorDir
            : null;
    }

    /**
     * Resolves a safe writable file path inside the actor's private staging directory.
     */
    public function resolveWritableFilePath(PermissionContext $context, string $fileName): ?string
    {
        $actorDir = $this->resolveActorDirectory($context);
        $cleanName = basename(trim($fileName));
        if ($actorDir === null || $cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return null;
        }

        return SafeStoragePathResolver::resolveWritable($actorDir, $cleanName);
    }

    /**
     * Validates and resolves a readable staged import file strictly within the actor's tier-isolated directory.
     *
     * @param list<string> $allowedExtensions
     */
    public function resolveReadableFilePath(
        PermissionContext $context,
        string $rawPath,
        array $allowedExtensions = ['csv', 'xlsx', 'txt', 'json', 'xml']
    ): ?string {
        return $this->resolveExistingFilePath($context, $rawPath, $allowedExtensions);
    }

    /**
     * Validates and resolves an existing staged import file strictly within the actor's directory.
     *
     * @param list<string> $allowedExtensions
     */
    public function resolveExistingFilePath(
        PermissionContext $context,
        string $rawPath,
        array $allowedExtensions = ['csv', 'xlsx', 'txt', 'json', 'xml']
    ): ?string {
        $trimmed = trim($rawPath);
        $baseName = basename($trimmed);
        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        if (
            $trimmed === ''
            || str_contains($trimmed, '..')
            || str_contains($trimmed, "\0")
            || !in_array($ext, $allowedExtensions, true)
        ) {
            return null;
        }

        $actorDir = $this->resolveActorDirectory($context);
        $realActorDir = $actorDir !== null ? realpath($actorDir) : false;
        $hasDirectoryPart = str_contains($trimmed, '/') || str_contains($trimmed, '\\');
        if ($realActorDir === false || ($hasDirectoryPart && realpath(dirname($trimmed)) !== $realActorDir)) {
            return null;
        }

        return SafeStoragePathResolver::resolve($realActorDir, $baseName);
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }
        if (file_exists($directory) || is_link($directory)) {
            return false;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $created = mkdir($directory, 0700, true);
        } finally {
            restore_error_handler();
        }

        return $created || is_dir($directory);
    }

    private function resolveTierSegment(PermissionContext $context): string
    {
        $tier = AppTier::tryFromTierId($context->actorTierId)
            ?? ($this->defaultTierCode !== null ? AppTier::tryFrom($this->defaultTierCode) : null)
            ?? (new TierPrefixResolver())->resolveTier();

        return $tier->value;
    }
}
