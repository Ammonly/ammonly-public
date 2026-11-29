<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use Exception;
use PDO;

/**
 * Flags active manual hotfixes with `health_warning` when an unhandled runtime error originates in a patched file.
 *
 * Intentionally never performs automatic runtime file rollback so an attacker cannot trigger exceptions
 * to downgrade a security hotfix back to a vulnerable version.
 *
 * @package App\Core\Updater\Service
 */
final class HotfixRuntimeHealthTracker
{
    public const string STATUS_HEALTH_WARNING = 'health_warning';

    public static function notifyCrashFile(
        string $absoluteFilePath,
        ?string $projectRoot = null,
        ?PDO $pdo = null,
        ?AppTier $explicitTier = null,
    ): int {
        try {
            $root = rtrim(str_replace('\\', '/', $projectRoot ?? dirname(__DIR__, 4)), '/');
            $relPath = self::resolveTrackableRelativePath($absoluteFilePath, $root);
            $effectivePdo = $relPath !== null ? ($pdo ?? FallbackPdoResolver::resolveDefaultConnection()) : null;
            if ($relPath === null || $effectivePdo === null) {
                return 0;
            }
            $tier = $explicitTier ?? UpdateStatePersistenceService::detectInstalledTier($root);
            $repo = new SqlSystemPatchRepository($effectivePdo, $tier->prefix());

            $flagged = 0;
            foreach ($repo->listPatches(1, 50)['items'] as $patch) {
                if (
                    $patch->status === 'active'
                    && in_array($relPath, $patch->touchedFiles, true)
                    && $repo->updatePatchStatus($patch->id, self::STATUS_HEALTH_WARNING)
                ) {
                    $flagged++;
                }
            }

            return $flagged;
        } catch (Exception) {
            return 0;
        }
    }

    private static function resolveTrackableRelativePath(string $absoluteFilePath, string $root): ?string
    {
        $normFile = str_replace('\\', '/', trim($absoluteFilePath));
        if ($normFile === '' || !str_starts_with($normFile, $root . '/')) {
            return null;
        }
        $relPath = ltrim(substr($normFile, strlen($root) + 1), '/');
        $isIgnored = $relPath === '' || str_starts_with($relPath, 'tests/') || str_starts_with($relPath, 'storage/');

        return $isIgnored ? null : $relPath;
    }
}
