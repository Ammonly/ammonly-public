<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Manages staged pending-manifest copies and atomic claim/read helpers for two-phase web updates
 * so `installed_manifest*.json` is never overwritten until Phase B succeeds.
 */
final readonly class TwoPhasePendingStateHelper
{
    private const string JSON_EXT = '.json';
    private const int PRIVATE_DIR_MODE = 0700;
    private const int PRIVATE_FILE_MODE = 0600;

    public static function stagePendingManifestCopy(
        string $projectRoot,
        string $stagingDir,
        string $finalizeToken,
    ): ?string {
        $cand = $stagingDir . '/manifest.json';
        $src = (!is_link($cand) && is_file($cand)) ? $cand : $stagingDir . '/ammonly/manifest.json';
        if (is_link($src) || !is_file($src)) {
            return null;
        }
        $dest = $projectRoot . '/storage/updates/pending_manifest_' . $finalizeToken . self::JSON_EXT;
        AtomicFileWriter::ensureSafeDirectory(dirname($dest), null, self::PRIVATE_DIR_MODE);
        AtomicFileWriter::copyFileAtomically($src, $dest, self::PRIVATE_FILE_MODE);

        return is_file($dest) ? $dest : null;
    }

    /** @param array<string, mixed> $state */
    public static function commitPendingManifestCopy(
        string $projectRoot,
        array $state,
        AppTier $tier,
        ?PDO $pdo = null,
    ): void {
        $src = isset($state['pending_manifest_path']) ? (string) $state['pending_manifest_path'] : '';
        if ($src === '' || is_link($src) || !is_file($src)) {
            return;
        }
        $updatesDir = $projectRoot . '/storage/updates';
        AtomicFileWriter::ensureSafeDirectory($updatesDir, null, 0750);
        AtomicFileWriter::copyFileAtomically(
            $src,
            $updatesDir . '/installed_manifest_' . $tier->value . self::JSON_EXT,
            self::PRIVATE_FILE_MODE
        );
        AtomicFileWriter::copyFileAtomically(
            $src,
            $updatesDir . '/installed_manifest' . self::JSON_EXT,
            self::PRIVATE_FILE_MODE
        );
        $manifestTier = strtolower(trim((string) ($state['manifest_tier'] ?? '')));
        if ($manifestTier === '' || $manifestTier === 'all') {
            self::mirrorManifestToCoHostedPeers($projectRoot, $updatesDir, $src, $tier, $pdo);
        }
        AtomicFileWriter::unlinkQuietly($src);
    }

    private static function mirrorManifestToCoHostedPeers(
        string $projectRoot,
        string $updatesDir,
        string $src,
        AppTier $tier,
        ?PDO $pdo,
    ): void {
        $coHostedPrefixes = SystemVersionBaselineRepairService::resolveCoHostedTierPrefixes($pdo, $projectRoot);
        foreach (AppTier::cases() as $peer) {
            if ($peer === $tier) {
                continue;
            }
            $peerManifest = $updatesDir . '/installed_manifest_' . $peer->value . self::JSON_EXT;
            $isCoHosted = in_array($peer->prefix(), $coHostedPrefixes, true)
                || (!is_link($peerManifest) && is_file($peerManifest));
            if ($isCoHosted) {
                AtomicFileWriter::copyFileAtomically($src, $peerManifest, self::PRIVATE_FILE_MODE);
            }
        }
    }

    /** @param array<string, mixed>|null $state */
    public static function cleanupPendingManifestCopy(?array $state): void
    {
        $src = is_array($state) && isset($state['pending_manifest_path'])
            ? (string) $state['pending_manifest_path']
            : '';
        if ($src !== '') {
            AtomicFileWriter::unlinkQuietly($src);
        }
    }

    /** @return array<string, mixed>|null */
    public static function readRawStateIgnoringExpiry(string $tokenFile): ?array
    {
        if (is_link($tokenFile) || !is_file($tokenFile) || !is_readable($tokenFile)) {
            return null;
        }
        $raw = AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($tokenFile));
        $decoded = (is_string($raw) && json_validate($raw)) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Normalizes post-update finalizer output and appends structured progress steps to the two-phase execution log.
     *
     * @param array<string, mixed>|null  $finalizerResult
     * @param list<array<string, mixed>> $log
     * @return array{
     *     schema_changes: int,
     *     preserved_retired_tables: list<string>,
     *     gateway_config_updated: bool,
     *     compose_stack_updated: bool
     * }
     */
    public static function appendFinalizerDiagnostics(
        ?array $finalizerResult,
        array &$log,
        int $cleanedRelease,
    ): array {
        $now = date('c');
        if ($cleanedRelease > 0) {
            $log[] = [
                'step'      => 'clean_release_overlay',
                'message'   => sprintf('Purged %d temporary extensions/release file(s).', $cleanedRelease),
                'timestamp' => $now,
            ];
        }
        $rawTables = is_array($finalizerResult['preserved_retired_tables'] ?? null)
            ? $finalizerResult['preserved_retired_tables']
            : [];
        $preservedRetired = array_values(array_filter(
            array_map(static fn(mixed $t): string => is_string($t) ? trim($t) : '', $rawTables),
            static fn(string $t): bool => $t !== ''
        ));
        if ($preservedRetired !== []) {
            $log[] = [
                'step'      => 'preserved_retired_tables',
                'message'   => sprintf(
                    'Preserved %d non-empty retired table(s) for manual operator review: %s.',
                    count($preservedRetired),
                    implode(', ', $preservedRetired)
                ),
                'timestamp' => $now,
            ];
        }
        $gatewayUpdated = (bool) ($finalizerResult['gateway_config_updated'] ?? false);
        if ($gatewayUpdated) {
            $log[] = [
                'step'      => 'docker_gateway',
                'message'   => 'Updated nginx-gateway.generated.conf; reload ammonly_ingress.',
                'timestamp' => $now,
            ];
        }
        $composeUpdated = (bool) ($finalizerResult['compose_stack_updated'] ?? false);
        if ($composeUpdated) {
            $log[] = [
                'step'      => 'docker_compose',
                'message'   => 'Updated docker-compose.generated.yml; recreate ingress and gotenberg.',
                'timestamp' => $now,
            ];
        }

        return [
            'schema_changes'           => (int) ($finalizerResult['schema_applied'] ?? 0),
            'preserved_retired_tables' => $preservedRetired,
            'gateway_config_updated'   => $gatewayUpdated,
            'compose_stack_updated'    => $composeUpdated,
        ];
    }
}
