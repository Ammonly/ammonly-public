<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * SQL implementation of WebAuthn hardware passkey credential persistence.
 */
final readonly class SqlWebAuthnCredentialRepository implements WebAuthnCredentialRepositoryInterface
{
    private const string SELECT_COLS = '`id`, `user_id`, `credential_id`, `public_key_pem`, `algorithm`, '
        . '`sign_count`, `aaguid`, `device_name`, `transports_json`, `special_access`, `created_at`, `last_used_at`';
    private const string UTC_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $table;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $safePrefix = AppTier::tryFromPrefix($resolvedPrefix)?->prefix() ?? AppTier::from('panel')->prefix();
        $this->table = $safePrefix . 'mod_user_webauthn_credentials';
    }

    /** {@inheritdoc} */
    public function findByCredentialId(string $credentialId): ?array
    {
        if (trim($credentialId) === '') {
            return null;
        }

        $sql = 'SELECT ' . self::SELECT_COLS . " FROM `{$this->table}` "
            . 'WHERE `credential_id` = :cid AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => trim($credentialId)]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->normalizeRow($row) : null;
    }

    /** {@inheritdoc} */
    public function findActiveByUser(int $userId): array
    {
        $sql = 'SELECT ' . self::SELECT_COLS . " FROM `{$this->table}` "
            . 'WHERE `user_id` = :uid AND `special_access` = 1 ORDER BY `id` DESC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':uid' => $userId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return array_map(fn(array $row): array => $this->normalizeRow($row), $rows);
        } catch (PDOException $e) {
            error_log('[SqlWebAuthnCredentialRepository] findActiveByUser failed: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function hasActiveCredentials(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$this->table}` WHERE `user_id` = :uid AND `special_access` = 1"
            );
            $stmt->execute([':uid' => $userId]);

            return ((int) $stmt->fetchColumn()) > 0;
        } catch (PDOException $e) {
            error_log('[SqlWebAuthnCredentialRepository] hasActiveCredentials failed: ' . $e->getMessage());
            return false;
        }
    }

    /** {@inheritdoc} */
    public function saveCredential(
        int $userId,
        string $credentialId,
        string $publicKeyPem,
        int $algorithm,
        int $signCount,
        string $deviceName,
        array $metadata = []
    ): int {
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $cleanName = trim($deviceName) !== '' ? trim($deviceName) : 'Security Key';
        $aaguid = is_string($metadata['aaguid'] ?? null) ? $metadata['aaguid'] : null;
        $transports = is_array($metadata['transports'] ?? null) ? array_values($metadata['transports']) : [];
        $transportsJson = $transports !== [] ? (string) json_encode($transports) : null;

        $sql = "INSERT INTO `{$this->table}` "
            . '(`user_id`, `credential_id`, `public_key_pem`, `algorithm`, `sign_count`, '
            . '`aaguid`, `device_name`, `transports_json`, `special_access`, `created_at`, `last_used_at`) '
            . 'VALUES (:uid, :cid, :pem, :alg, :scnt, :aaguid, :dname, :trans, 1, :cat, :lut)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':uid'    => $userId,
            ':cid'    => $credentialId,
            ':pem'    => $publicKeyPem,
            ':alg'    => $algorithm,
            ':scnt'   => max(0, $signCount),
            ':aaguid' => $aaguid,
            ':dname'  => $cleanName,
            ':trans'  => $transportsJson,
            ':cat'    => $nowStr,
            ':lut'    => $nowStr,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function updateSignCountAndLastUsed(int $id, int $newSignCount): bool
    {
        $safeCount = max(0, $newSignCount);
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->table}` SET `sign_count` = :scnt, `last_used_at` = :lut "
            . 'WHERE `id` = :id AND `special_access` = 1 '
            . 'AND (`sign_count` < :scnt_gt OR (`sign_count` = 0 AND :scnt_zero = 0))'
        );
        $stmt->bindValue(':scnt', $safeCount, PDO::PARAM_INT);
        $stmt->bindValue(':lut', $nowStr, PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':scnt_gt', $safeCount, PDO::PARAM_INT);
        $stmt->bindValue(':scnt_zero', $safeCount, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function revokeCredential(int $userId, int $id): bool
    {
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->table}` SET `special_access` = 0, `revoked_at` = :rev "
            . 'WHERE `id` = :id AND `user_id` = :uid AND `special_access` = 1'
        );
        $stmt->execute([':rev' => $nowStr, ':id' => $id, ':uid' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        $rawTransports = isset($row['transports_json']) && is_string($row['transports_json'])
            ? $row['transports_json']
            : '';

        return [
            'id'             => (int) ($row['id'] ?? 0),
            'user_id'        => (int) ($row['user_id'] ?? 0),
            'credential_id'  => (string) ($row['credential_id'] ?? ''),
            'public_key_pem' => (string) ($row['public_key_pem'] ?? ''),
            'algorithm'      => (int) ($row['algorithm'] ?? CoseKeyToPemConverter::ALG_ES256),
            'sign_count'     => (int) ($row['sign_count'] ?? 0),
            'aaguid'         => isset($row['aaguid']) ? (string) $row['aaguid'] : null,
            'device_name'    => (string) ($row['device_name'] ?? 'Security Key'),
            'transports'     => $rawTransports !== '' ? array_values(JsonArrayHelper::decode($rawTransports)) : [],
            'created_at'     => (string) ($row['created_at'] ?? ''),
            'last_used_at'   => isset($row['last_used_at']) ? (string) $row['last_used_at'] : null,
        ];
    }
}
