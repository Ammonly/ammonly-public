<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * SQL implementation of atomic SSO/MFA/WebAuthn state and replay protection ledger.
 */
final readonly class SqlSsoAuthStateRepository implements SsoAuthStateRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $table;
    private EncryptionServiceInterface $encryption;
    private NtpTimeSyncServiceInterface $timeService;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EncryptionServiceInterface $encryption = null,
        ?NtpTimeSyncServiceInterface $timeService = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $safePrefix = AppTier::tryFromPrefix($resolvedPrefix)?->prefix() ?? AppTier::from('panel')->prefix();
        $this->table = $safePrefix . 'mod_sso_auth_states';
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
        $this->timeService = $timeService ?? new NtpTimeSyncService();
    }

    /** {@inheritdoc} */
    public function storeState(
        string $rawState,
        string $stateType,
        int $tierId,
        int $ttlSeconds = 300,
        ?int $providerId = null,
        array $context = []
    ): void {
        $nowTs = $this->timeService->getAdjustedTimestamp();
        $nowStr = gmdate(self::DATETIME_FORMAT, $nowTs);
        $expStr = gmdate(self::DATETIME_FORMAT, $nowTs + max(30, $ttlSeconds));
        $pkceVerifier = $context['pkce_verifier'] ?? null;
        $rawNonce = $context['raw_nonce'] ?? null;
        $metadata = $context['metadata'] ?? [];
        $encryptedPkce = is_string($pkceVerifier) && $pkceVerifier !== ''
            ? $this->encryption->encrypt($pkceVerifier)
            : null;
        $nonceHash = is_string($rawNonce) && $rawNonce !== '' ? hash('sha256', $rawNonce) : null;
        $metaJson = is_array($metadata) && $metadata !== []
            ? (string) json_encode($metadata, JSON_UNESCAPED_SLASHES)
            : null;

        $sql = "INSERT INTO `{$this->table}` "
            . '(`state_hash`, `state_type`, `provider_id`, `tier_id`, `nonce_hash`, '
            . '`pkce_verifier_encrypted`, `saml_request_id`, `return_path`, `step_up_user_id`, '
            . '`metadata_json`, `special_access`, `created_at`, `expires_at`, `consumed_at`) '
            . 'VALUES (:shash, :stype, :pid, :tid, :nhash, :pkce, :sreq, :rpath, :suid, '
            . ':meta, 1, :cat, :eat, NULL)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':shash' => hash('sha256', $rawState),
            ':stype' => $stateType,
            ':pid'   => $providerId,
            ':tid'   => $tierId,
            ':nhash' => $nonceHash,
            ':pkce'  => $encryptedPkce,
            ':sreq'  => $context['saml_request_id'] ?? null,
            ':rpath' => $context['return_path'] ?? null,
            ':suid'  => $context['step_up_user_id'] ?? null,
            ':meta'  => $metaJson,
            ':cat'   => $nowStr,
            ':eat'   => $expStr,
        ]);
    }

    /** {@inheritdoc} */
    public function consumeState(string $rawState, string $expectedType, ?int $expectedTierId = null): ?array
    {
        if (trim($rawState) === '') {
            return null;
        }

        $stateHash = hash('sha256', $rawState);
        $nowStr = gmdate(self::DATETIME_FORMAT, $this->timeService->getAdjustedTimestamp());

        $selectSql = 'SELECT `id`, `provider_id`, `tier_id`, `nonce_hash`, `pkce_verifier_encrypted`, '
            . '`saml_request_id`, `return_path`, `step_up_user_id`, `metadata_json` '
            . "FROM `{$this->table}` "
            . 'WHERE `state_hash` = :shash AND `state_type` = :stype '
            . 'AND `consumed_at` IS NULL AND `expires_at` >= :now AND `special_access` = 1 LIMIT 1';

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute([':shash' => $stateHash, ':stype' => $expectedType, ':now' => $nowStr]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            $row === false
            || ($expectedTierId !== null && $expectedTierId > 0 && (int) $row['tier_id'] !== $expectedTierId)
            || !$this->markRowConsumed((int) $row['id'], $nowStr)
        ) {
            return null;
        }

        return $this->hydrateConsumedRow($row);
    }

    /** {@inheritdoc} */
    public function consumeSamlRequestState(string $samlRequestId, int $expectedTierId): ?array
    {
        if (trim($samlRequestId) === '') {
            return null;
        }

        $nowStr = gmdate(self::DATETIME_FORMAT, $this->timeService->getAdjustedTimestamp());
        $selectSql = 'SELECT `id`, `provider_id`, `tier_id`, `nonce_hash`, `pkce_verifier_encrypted`, '
            . '`saml_request_id`, `return_path`, `step_up_user_id`, `metadata_json` '
            . "FROM `{$this->table}` "
            . 'WHERE `saml_request_id` = :sreq AND `state_type` = :stype '
            . 'AND `consumed_at` IS NULL AND `expires_at` >= :now AND `special_access` = 1 LIMIT 1';

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute([
            ':sreq'  => $samlRequestId,
            ':stype' => self::TYPE_SAML_AUTHN,
            ':now'   => $nowStr,
        ]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            $row === false
            || ($expectedTierId > 0 && (int) $row['tier_id'] !== $expectedTierId)
            || !$this->markRowConsumed((int) $row['id'], $nowStr)
        ) {
            return null;
        }

        return $this->hydrateConsumedRow($row);
    }

    /** {@inheritdoc} */
    public function recordConsumedToken(
        string $rawToken,
        string $stateType,
        int $tierId,
        int $ttlSeconds = 300,
        ?int $providerId = null
    ): bool {
        if (trim($rawToken) === '') {
            return false;
        }

        $nowTs = $this->timeService->getAdjustedTimestamp();
        $nowStr = gmdate(self::DATETIME_FORMAT, $nowTs);
        $expStr = gmdate(self::DATETIME_FORMAT, $nowTs + max(30, $ttlSeconds));
        $tokenHash = hash('sha256', $rawToken);

        $sql = "INSERT INTO `{$this->table}` "
            . '(`state_hash`, `state_type`, `provider_id`, `tier_id`, `special_access`, '
            . '`created_at`, `expires_at`, `consumed_at`) '
            . 'VALUES (:shash, :stype, :pid, :tid, 1, :cat, :eat, :cons)';

        try {
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute([
                ':shash' => $tokenHash,
                ':stype' => $stateType,
                ':pid'   => $providerId,
                ':tid'   => $tierId,
                ':cat'   => $nowStr,
                ':eat'   => $expStr,
                ':cons'  => $nowStr,
            ]);
        } catch (PDOException $e) {
            return $this->resolveConsumeExceptionResult($e);
        }
    }

    private function resolveConsumeExceptionResult(PDOException $e): bool
    {
        if ($this->isUniqueConstraintViolation($e)) {
            return false;
        }
        if ($this->isMissingTableException($e)) {
            error_log(
                '[SqlSsoAuthStateRepository] Missing auth state ledger table (failing closed): ' . $e->getMessage()
            );
            return false;
        }

        throw $e;
    }

    /** {@inheritdoc} */
    public function isTokenConsumed(string $rawToken, string $stateType): bool
    {
        if (trim($rawToken) === '') {
            return true;
        }

        $nowStr = gmdate(self::DATETIME_FORMAT, $this->timeService->getAdjustedTimestamp());
        $sql = "SELECT `id` FROM `{$this->table}` "
            . 'WHERE `state_hash` = :shash AND `state_type` = :stype '
            . 'AND `consumed_at` IS NOT NULL AND `expires_at` >= :now LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':shash' => hash('sha256', $rawToken),
                ':stype' => $stateType,
                ':now'   => $nowStr,
            ]);

            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            if ($this->isMissingTableException($e)) {
                error_log(
                    '[SqlSsoAuthStateRepository] Missing auth state ledger table (failing closed): ' . $e->getMessage()
                );
                return true;
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function purgeExpired(): int
    {
        $nowStr = gmdate(self::DATETIME_FORMAT, $this->timeService->getAdjustedTimestamp());
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->table}` WHERE `expires_at` < :now");
        $stmt->execute([':now' => $nowStr]);

        return $stmt->rowCount();
    }

    private function markRowConsumed(int $id, string $nowStr): bool
    {
        $upd = $this->pdo->prepare(
            "UPDATE `{$this->table}` SET `consumed_at` = :cons "
            . 'WHERE `id` = :id AND `consumed_at` IS NULL AND `expires_at` >= :now'
        );
        $upd->execute([':cons' => $nowStr, ':id' => $id, ':now' => $nowStr]);

        return $upd->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     provider_id: int|null,
     *     tier_id: int,
     *     nonce_hash: string|null,
     *     pkce_verifier: string|null,
     *     saml_request_id: string|null,
     *     return_path: string|null,
     *     step_up_user_id: int|null,
     *     metadata: array<string, mixed>
     * }
     */
    private function hydrateConsumedRow(array $row): array
    {
        $encryptedPkce = isset($row['pkce_verifier_encrypted']) ? (string) $row['pkce_verifier_encrypted'] : '';
        $pkceVerifier = $encryptedPkce !== '' ? $this->encryption->decrypt($encryptedPkce) : null;
        $rawMeta = isset($row['metadata_json']) && is_string($row['metadata_json']) ? $row['metadata_json'] : '';

        return [
            'provider_id'     => isset($row['provider_id']) ? (int) $row['provider_id'] : null,
            'tier_id'         => (int) ($row['tier_id'] ?? 1),
            'nonce_hash'      => isset($row['nonce_hash']) ? (string) $row['nonce_hash'] : null,
            'pkce_verifier'   => $pkceVerifier,
            'saml_request_id' => isset($row['saml_request_id']) ? (string) $row['saml_request_id'] : null,
            'return_path'     => isset($row['return_path']) ? (string) $row['return_path'] : null,
            'step_up_user_id' => isset($row['step_up_user_id']) ? (int) $row['step_up_user_id'] : null,
            'metadata'        => $rawMeta !== '' ? JsonArrayHelper::decode($rawMeta) : [],
        ];
    }

    private function isUniqueConstraintViolation(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return $e->getCode() === '23000'
            || str_contains($msg, 'unique')
            || str_contains($msg, 'duplicate');
    }

    private function isMissingTableException(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return $e->getCode() === '42S02'
            || str_contains($msg, 'no such table')
            || str_contains($msg, "doesn't exist");
    }
}
