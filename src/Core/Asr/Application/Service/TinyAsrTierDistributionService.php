<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterTierClientRuntimeRegistry;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Repository\TinyAsrIntegrationRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDOException;

/**
 * Unidirectional Control-Plane distributor (`Panel -> Tiers`) for TinyASR configuration and pack archives.
 *
 * @package App\Core\Asr\Application\Service
 */
final readonly class TinyAsrTierDistributionService
{
    private const string SYSTEM_SYNC_PATH = '/api/v1/system/asr/sync-pack';
    private const int CHUNK_RAW_BYTES = 1_048_576;

    public function __construct(
        private TinyAsrIntegrationRepositoryInterface $repository,
        private TinyAsrPackStorageService $storage,
        private ?TierApiClientInterface $tierClient = null,
    ) {
    }

    /**
     * @param array<string, mixed> $panelRecord
     * @param list<string>         $packFiles
     * @return array<string, array{synced: bool, files: int}>
     */
    public function distributeFromPanel(array $panelRecord, array $packFiles): array
    {
        $targetScope = strtolower(trim((string) ($panelRecord['target_tiers'] ?? 'panel,workspace,cms')));
        $client = $this->tierClient ?? ClusterTierClientRuntimeRegistry::get();
        $summary = [];

        foreach ($this->resolveSubordinateTiers() as $tier) {
            $isTargeted = $this->isTierInScope($tier->value, $targetScope);
            $payloadRecord = $panelRecord;
            if (!$isTargeted) {
                $payloadRecord['status'] = 'inactive';
            }

            $pushedFiles = 0;
            $s2sOk = false;

            if ($client !== null) {
                $cfgRes = $client->post(
                    $tier,
                    self::SYSTEM_SYNC_PATH,
                    [
                        'operation'         => 'config',
                        'integrationRecord' => $payloadRecord,
                    ],
                    ApiPlane::System
                );
                $s2sOk = $cfgRes->isSuccessful();
                if ($isTargeted && $s2sOk) {
                    $pushedFiles = $this->pushMissingPacksOverS2s($client, $tier, $packFiles);
                }
            } else {
                $s2sOk = $this->tryDirectSameDbUpsertFallback($tier, $payloadRecord);
            }

            $summary[$tier->value] = ['synced' => $s2sOk, 'files' => $pushedFiles];
        }

        return $summary;
    }

    /**
     * @param list<string> $packFiles
     */
    private function pushMissingPacksOverS2s(
        TierApiClientInterface $client,
        AppTier $targetTier,
        array $packFiles,
    ): int {
        $pushed = 0;
        foreach (array_values(array_unique($packFiles)) as $fileName) {
            $meta = TinyAsrPackCatalog::findPack($fileName);
            $localPath = $meta !== null ? $this->storage->resolveVerifiedPackPath($meta['file']) : null;
            if ($meta === null || $localPath === null) {
                continue;
            }

            $probe = $client->post(
                $targetTier,
                self::SYSTEM_SYNC_PATH,
                [
                    'operation' => 'probe',
                    'fileName'  => $meta['file'],
                    'sha256'    => $meta['sha256'],
                ],
                ApiPlane::System
            );
            if ($probe->isSuccessful() && !empty($probe->data['present'])) {
                continue;
            }

            if ($this->streamPackChunks($client, $targetTier, $meta['file'], $meta['sha256'], $localPath)) {
                $pushed++;
            }
        }

        return $pushed;
    }

    private function streamPackChunks(
        TierApiClientInterface $client,
        AppTier $targetTier,
        string $fileName,
        string $sha256,
        string $localPath,
    ): bool {
        $size = (int) filesize($localPath);
        $fp = $size > 0 ? fopen($localPath, 'rb') : false;
        if (!is_resource($fp)) {
            return false;
        }

        $totalChunks = max(1, (int) ceil($size / self::CHUNK_RAW_BYTES));
        $ok = true;
        try {
            for ($idx = 0; $idx < $totalChunks; $idx++) {
                $rawChunk = fread($fp, self::CHUNK_RAW_BYTES);
                if (!is_string($rawChunk) || $rawChunk === '') {
                    $ok = false;
                    break;
                }
                $res = $client->post(
                    $targetTier,
                    self::SYSTEM_SYNC_PATH,
                    [
                        'operation'   => 'chunk',
                        'fileName'    => $fileName,
                        'sha256'      => $sha256,
                        'chunkIndex'  => $idx,
                        'totalChunks' => $totalChunks,
                        'chunkBase64' => base64_encode($rawChunk),
                    ],
                    ApiPlane::System
                );
                if (!$res->isSuccessful()) {
                    $ok = false;
                    break;
                }
            }
        } finally {
            fclose($fp);
        }

        return $ok;
    }

    /** @return list<AppTier> */
    private function resolveSubordinateTiers(): array
    {
        $tiers = [];
        foreach (TierRegistry::names() as $name) {
            $tier = AppTier::tryFromProfile($name);
            if ($tier !== null && !$tier->isControlPlane()) {
                $tiers[] = $tier;
            }
        }

        return $tiers;
    }

    private function isTierInScope(string $tierSlug, string $scopeCsv): bool
    {
        if ($scopeCsv === '' || $scopeCsv === 'all') {
            return true;
        }
        $tokens = array_filter(array_map('trim', explode(',', $scopeCsv)));

        return in_array($tierSlug, $tokens, true)
            || ($tierSlug !== 'panel' && in_array('workload', $tokens, true));
    }

    /** @param array<string, mixed> $payloadRecord */
    private function tryDirectSameDbUpsertFallback(AppTier $tier, array $payloadRecord): bool
    {
        try {
            $this->repository->upsertSyncedTierRecord($tier, $payloadRecord);

            return true;
        } catch (PDOException $e) {
            error_log('[TinyAsrTierDistributionService] Direct tier fallback skipped: ' . $e->getMessage());

            return false;
        }
    }
}
