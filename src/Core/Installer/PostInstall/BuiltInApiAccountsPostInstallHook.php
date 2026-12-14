<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Service\TopologyManifestWriter;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\NodeClusterIdentityService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Provisions built-in 3-plane API accounts (`system_panel`, `guest_<tier>`, `local_cron_<tier>`)
 * and ensures local asymmetric Ed25519 Panel cluster identity pinning during tier installation.
 */
final class BuiltInApiAccountsPostInstallHook implements PostInstallHookInterface
{
    private ?string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = $basePath;
    }

    /** {@inheritdoc} */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        unset($options);
        $rawTierId = $tierConfig['id'] ?? 1;
        $tier = AppTier::tryFromTierId(is_numeric($rawTierId) ? (int) $rawTierId : 1) ?? AppTier::from('panel');
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix);
        $table = $safePrefix . 'core_api_key_records';

        if (!$this->hasExtendedColumns($pdo, $table)) {
            return;
        }

        $this->seedBuiltInTierAccounts($pdo, $table, $tier);
        $this->ensureLocalPanelIdentityPinning($tier);
    }

    private function seedBuiltInTierAccounts(PDO $pdo, string $table, AppTier $tier): void
    {
        $tierName = $tier->value;
        $tierId = $tier->tierId();
        $accounts = [
            [
                'key_prefix'     => 'sys_panel_' . $tierName,
                'name'           => 'Panel Control Plane (' . $tier->displayName() . ')',
                'api_plane'      => ApiPlane::System->value,
                'bound_user_id'  => 1,
                'profile_id'     => 1,
                'access_id'      => 1,
                'ownership_mode' => ApiOwnershipMode::User->value,
                'rate_limit'     => 6000,
                'max_records'    => 1_000_000,
                'scopes'         => '["system"]',
                'description'    => 'Built-in asymmetric Ed25519 control and sync channel from Panel',
            ],
            [
                'key_prefix'     => 'local_ssr_' . $tierName,
                'name'           => 'Local SSR Presentation (' . $tier->displayName() . ')',
                'api_plane'      => ApiPlane::User->value,
                'bound_user_id'  => 1,
                'profile_id'     => 1,
                'access_id'      => 1,
                'ownership_mode' => ApiOwnershipMode::User->value,
                'rate_limit'     => 6000,
                'max_records'    => 1_000_000,
                'scopes'         => '["*"]',
                'description'    => 'Built-in local SSR presentation gateway executing user sub-requests',
            ],
            [
                'key_prefix'     => 'local_cron_' . $tierName,
                'name'           => 'Local CRON Worker (' . $tier->displayName() . ')',
                'api_plane'      => ApiPlane::User->value,
                'bound_user_id'  => 1,
                'profile_id'     => 1,
                'access_id'      => 1,
                'ownership_mode' => ApiOwnershipMode::User->value,
                'rate_limit'     => 3000,
                'max_records'    => 500_000,
                'scopes'         => '["system","cron"]',
                'description'    => 'Built-in background scheduler identity executing in-process sub-requests',
            ],
            [
                'key_prefix'     => 'guest_' . $tierName,
                'name'           => 'Guest Visitor (' . $tier->displayName() . ')',
                'api_plane'      => ApiPlane::Guest->value,
                'bound_user_id'  => null,
                'profile_id'     => 2,
                'access_id'      => 2,
                'ownership_mode' => ApiOwnershipMode::EphemeralToken->value,
                'rate_limit'     => $tier === AppTier::from('shop') ? 180 : 60,
                'max_records'    => $tier === AppTier::from('shop') ? 2000 : 200,
                'scopes'         => '["guest"]',
                'description'    => 'Built-in pre-authentication and restricted public plane identity',
            ],
        ];

        foreach ($accounts as $acc) {
            $this->upsertBuiltInAccount($pdo, $table, $tierId, $acc);
        }
    }

    /** @param array<string, mixed> $acc */
    private function upsertBuiltInAccount(PDO $pdo, string $table, int $tierId, array $acc): void
    {
        $prefixKey = (string) $acc['key_prefix'];
        $existingId = $this->findExistingByPrefix($pdo, $table, $tierId, $prefixKey);
        if ($existingId !== null) {
            return;
        }

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO `{$table}`
                 (`name`, `api_plane`, `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`,
                  `key_prefix`, `key_hash`, `scopes`, `rate_limit`, `max_records_per_hour`,
                  `is_system_account`, `is_active`, `description`, `special_access`, `tier_id`, `created_by`, `owner`)
                 VALUES
                 (:name, :plane, :buid, :pid, :aid, :omode,
                  :pfx, :khash, :scopes, :rlimit, :maxrec,
                  1, 1, :descr, 1, :tid, 1, 1)"
            );
            $stmt->execute([
                'name'   => (string) $acc['name'],
                'plane'  => (string) $acc['api_plane'],
                'buid'   => $acc['bound_user_id'],
                'pid'    => (int) $acc['profile_id'],
                'aid'    => (int) $acc['access_id'],
                'omode'  => (string) $acc['ownership_mode'],
                'pfx'    => $prefixKey,
                'khash'  => hash('sha256', 'builtin-non-bearer:' . $prefixKey . ':' . bin2hex(random_bytes(16))),
                'scopes' => (string) $acc['scopes'],
                'rlimit' => (int) $acc['rate_limit'],
                'maxrec' => (int) $acc['max_records'],
                'descr'  => (string) $acc['description'],
                'tid'    => $tierId,
            ]);
        } catch (PDOException $e) {
            error_log('[BuiltInApiAccountsPostInstallHook] upsert notice: ' . $e->getMessage());
        }
    }

    private function findExistingByPrefix(PDO $pdo, string $table, int $tierId, string $prefixKey): ?int
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT `id` FROM `{$table}` WHERE `tier_id` = :tid AND `key_prefix` = :pfx LIMIT 1"
            );
            $stmt->execute(['tid' => $tierId, 'pfx' => $prefixKey]);
            $val = $stmt->fetchColumn();
            $stmt->closeCursor();

            return ($val !== false && is_numeric($val)) ? (int) $val : null;
        } catch (PDOException $e) {
            error_log('[BuiltInApiAccountsPostInstallHook] lookup notice: ' . $e->getMessage());

            return null;
        }
    }

    private function hasExtendedColumns(PDO $pdo, string $table): bool
    {
        try {
            $stmt = $pdo->query("SELECT `api_plane`, `ownership_mode`, `is_system_account` FROM `{$table}` LIMIT 1");
            if ($stmt !== false) {
                $stmt->closeCursor();

                return true;
            }

            return false;
        } catch (PDOException $e) {
            error_log('[BuiltInApiAccountsPostInstallHook] schema check notice: ' . $e->getMessage());

            return false;
        }
    }

    private function ensureLocalPanelIdentityPinning(AppTier $tier): void
    {
        if (!$this->shouldSelfPinLocalPanelIdentity($tier)) {
            return;
        }

        try {
            $identityService = new NodeClusterIdentityService($this->basePath);
            $identity = $identityService->ensureIdentity();
            $peerStore = new ClusterPeerKeyStore($this->basePath);

            $existingPanel = $peerStore->getPeer(AppTier::from('panel')) ?? [];
            $pairedAt = is_string($existingPanel['paired_at'] ?? null) && $existingPanel['paired_at'] !== ''
                ? $existingPanel['paired_at']
                : date('Y-m-d H:i:s');

            $peerStore->savePeer(AppTier::from('panel'), array_merge($existingPanel, [
                'tier'        => AppTier::from('panel')->value,
                'node_uuid'   => $identity['node_uuid'],
                'fingerprint' => $identity['fingerprint'],
                'public_key'  => $identity['public_key'],
                'algorithm'   => $identity['algorithm'],
                'paired_at'   => $pairedAt,
            ]));
        } catch (Exception $e) {
            error_log('[BuiltInApiAccountsPostInstallHook] cluster identity notice: ' . $e->getMessage());
        }
    }

    private function shouldSelfPinLocalPanelIdentity(AppTier $tier): bool
    {
        if ($tier->isControlPlane()) {
            return true;
        }

        $rootDir = $this->basePath ?? dirname(__DIR__, 4);
        $manifest = TopologyManifestWriter::load($rootDir);
        if ($manifest === null) {
            return false;
        }

        $mode = (string) ($manifest['mode'] ?? '');
        $enabled = is_array($manifest['enabled_tiers'] ?? null) ? $manifest['enabled_tiers'] : [];

        return $mode === InstallBlueprintDto::TOPOLOGY_SINGLE_SERVER
            && in_array(AppTier::from('panel')->profileName(), $enabled, true);
    }
}
