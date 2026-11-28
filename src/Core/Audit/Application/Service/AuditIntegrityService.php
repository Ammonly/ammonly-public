<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Model\IntegrityVerificationResult;
use App\Core\Audit\Domain\Repository\AuditMaintenanceRepositoryInterface;
use App\Core\Audit\Infrastructure\Repository\SqlAuditMaintenanceRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Audit Trail Cryptographic Integrity Service.
 *
 * Implements NIST SP 800-53 AU-9 (Protection of Audit Information) through sequential
 * HMAC-SHA256 cryptographic hash chaining and automated tampering verification.
 *
 * @package App\Core\Audit\Application\Service
 */
readonly class AuditIntegrityService
{
    /** @var list<string> Strict allowlist of CRUD audit tables verified by this service. */
    public const array ALLOWED_TABLES = AuditMaintenanceRepositoryInterface::ALLOWED_CHAIN_TABLES;

    /** Default genesis hash for the first record in an audit chain. */
    public const string GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $prefix;
    private AuditMaintenanceRepositoryInterface $repository;
    private string $secretKey;

    /**
     * AuditIntegrityService constructor.
     *
     * Accepts {@see AuditMaintenanceRepositoryInterface} for DDD dependency inversion,
     * with backwards-compatible fallback for raw {@see PDO} callers.
     *
     * @param PDO|AuditMaintenanceRepositoryInterface  $repositorySource Repository contract or legacy PDO connection.
     * @param string|null                              $secretKey        Optional HMAC secret key.
     * @param string|null                              $prefix           Table prefix.
     * @param AuditMaintenanceRepositoryInterface|null $repository       Optional explicit repository override.
     */
    public function __construct(
        PDO|AuditMaintenanceRepositoryInterface $repositorySource,
        ?string $secretKey = null,
        ?string $prefix = null,
        ?AuditMaintenanceRepositoryInterface $repository = null,
    ) {
        $this->secretKey = $this->resolveSecretKey($secretKey);
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->repository = $this->resolveRepository($repositorySource, $repository);
    }

    private function resolveRepository(
        PDO|AuditMaintenanceRepositoryInterface $source,
        ?AuditMaintenanceRepositoryInterface $override,
    ): AuditMaintenanceRepositoryInterface {
        if ($override !== null) {
            return $override;
        }
        if ($source instanceof AuditMaintenanceRepositoryInterface) {
            return $source;
        }

        return new SqlAuditMaintenanceRepository($source, $this->prefix);
    }

    private function resolveSecretKey(?string $explicitKey): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-audit-chain-hmac-v1',
            dedicatedEnvKeys: ['AMMONLY_AUDIT_HMAC_KEY'],
            explicitKey: $explicitKey,
            missingErrorMessage: 'Audit HMAC key is not configured and config/settings/security.php is missing.'
        );
    }

    /**
     * Calculates the cryptographic HMAC-SHA256 record hash for an audit entry.
     *
     * @return string 64-character lowercase hex HMAC-SHA256 string.
     */
    public function computeRecordHash(
        string  $prevHash,
        string  $moduleName,
        int     $recordId,
        string  $payload,
        ?int    $actorId,
        string  $ipAddress,
        ?string $requestId
    ): string {
        $data = implode('|', [
            $prevHash,
            $moduleName,
            (string) $recordId,
            $payload,
            (string) ($actorId ?? 0),
            $ipAddress,
            $requestId ?? 'none',
        ]);

        return hash_hmac('sha256', $data, $this->secretKey);
    }

    /**
     * Fetches the latest record_hash from an allowlisted audit table.
     *
     * @param string      $tableName      Unprefixed audit table name (e.g. 'logs_audit_create_records').
     * @param string|null $prefixOverride Optional table prefix override.
     * @return string Latest record hash or GENESIS_HASH if table is empty.
     */
    public function getLatestHash(string $tableName, ?string $prefixOverride = null): string
    {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_TABLES);

        return $this->repository->fetchLatestHash($validTable, self::GENESIS_HASH, $prefixOverride);
    }

    /**
     * Verifies the cryptographic integrity of an allowlisted audit table's hash chain.
     *
     * Never exposes expected HMAC-SHA256 digests in violation messages (prevents signing oracle).
     *
     * @param string      $tableName      Allowlisted audit table name without prefix.
     * @param int         $limit          Maximum records to verify.
     * @param string|null $prefixOverride Optional table prefix override.
     * @return IntegrityVerificationResult Verification outcome report.
     */
    public function verifyTableChain(
        string $tableName,
        int $limit = 1000,
        ?string $prefixOverride = null
    ): IntegrityVerificationResult {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_TABLES);
        $violations = [];
        $verifiedCount = 0;
        $latestHash = null;

        try {
            $rows = $this->repository->fetchChainRecords($validTable, $limit, $prefixOverride);
            $expectedPrevHash = self::GENESIS_HASH;

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $prevHash = (string) ($row['prev_hash'] ?? '');
                $recordHash = (string) ($row['record_hash'] ?? '');

                if (!hash_equals($expectedPrevHash, $prevHash)) {
                    $violations[] = "Record #{$id}: Broken chain linkage detected.";
                }

                $computed = $this->computeRowHash($prevHash, $row);
                if (!hash_equals($computed, $recordHash)) {
                    $violations[] = "Record #{$id}: Cryptographic signature verification failed.";
                }

                $expectedPrevHash = $recordHash;
                $latestHash = $recordHash;
                $verifiedCount++;
            }
        } catch (PDOException $e) {
            error_log('[AuditIntegrityService] ' . $e->getMessage());
            $violations[] = 'Database query error during verification.';
        }

        return new IntegrityVerificationResult(
            isValid:       $violations === [],
            table:         $validTable,
            verifiedCount: $verifiedCount,
            violations:    $violations,
            latestHash:    $latestHash
        );
    }

    /** @param array<string, mixed> $row */
    private function computeRowHash(string $prevHash, array $row): string
    {
        return $this->computeRecordHash(
            $prevHash,
            (string) $row['module_name'],
            (int) $row['record_id'],
            (string) $row['payload'],
            $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            (string) $row['ip_address'],
            $row['request_id'] !== null ? (string) $row['request_id'] : null
        );
    }
}
