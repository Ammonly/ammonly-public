<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Mfa\MfaTotpService;
use App\Core\Security\Mfa\MfaTotpServiceInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserMfaRecoveryCodeRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserMfaRecoveryCodeRepository;
use PDO;

/**
 * Dedicated application service for managing single-use MFA recovery backup codes (`#217`).
 *
 * Hashes codes with HKDF-derived `HMAC-SHA256` bound to `{tableCodes}:{userId}` while preserving
 * backward-compatible verification for pre-existing 10-hex SHA-256 recovery codes until rotated.
 */
final readonly class UserMfaRecoveryCodeService
{
    private const string HKDF_DOMAIN_INFO = 'ammonly-mfa-recovery-codes-v1';

    private MfaTotpServiceInterface $totpService;
    private UserMfaRecoveryCodeRepositoryInterface $repository;
    private string $tableCodes;
    private ?PDO $pdo;

    public function __construct(
        PDO|UserMfaRecoveryCodeRepositoryInterface $storage,
        ?MfaTotpServiceInterface $totpService = null,
        ?string $tableCodes = null
    ) {
        $this->totpService = $totpService ?? new MfaTotpService();
        $this->tableCodes = $tableCodes ?? AppTier::workspace()->moduleSubTable('user_mfa_recovery_codes');
        $this->pdo = $storage instanceof PDO ? $storage : null;
        $this->repository = $storage instanceof UserMfaRecoveryCodeRepositoryInterface
            ? $storage
            : new SqlUserMfaRecoveryCodeRepository($storage, $this->tableCodes);
    }

    public function hasExistingCodes(int $userId): bool
    {
        return $this->repository->hasUnusedCodes($userId);
    }

    /**
     * @return list<string> Plaintext recovery codes for one-time display.
     */
    public function generateAndStoreCodes(int $userId, int $count = 0): array
    {
        $effectiveCount = $this->resolveBatchCount($count);
        $plainCodes = array_values($this->totpService->generateRecoveryCodes($effectiveCount));
        $hashes = array_map(
            fn(string $code): string => $this->hashRecoveryCode($userId, $this->normalizeCode($code)),
            $plainCodes
        );
        $this->repository->storeCodeHashes($userId, $hashes);

        return $plainCodes;
    }

    /**
     * @return list<string> Plaintext recovery codes for one-time display.
     */
    public function regenerateCodes(int $userId, int $count = 0): array
    {
        $effectiveCount = $this->resolveBatchCount($count);
        $plainCodes = array_values($this->totpService->generateRecoveryCodes($effectiveCount));
        $hashes = array_map(
            fn(string $code): string => $this->hashRecoveryCode($userId, $this->normalizeCode($code)),
            $plainCodes
        );
        $this->repository->replaceCodeHashes($userId, $hashes);

        return $plainCodes;
    }

    /**
     * Verifies single-use emergency recovery code and burns it if valid.
     */
    public function verifyCode(int $userId, string $code): bool
    {
        $normalized = $this->normalizeCode($code);
        $len = strlen($normalized);
        $isAllowedLength = $len === 10 || ($len >= 16 && $len <= 32 && $len % 2 === 0);
        if (!$isAllowedLength || !ctype_xdigit($normalized)) {
            return false;
        }

        foreach ($this->candidateHashes($userId, $normalized) as $candidateHash) {
            if ($this->repository->consumeCodeHash($userId, $candidateHash)) {
                return true;
            }
        }

        return false;
    }

    private function resolveBatchCount(int $requestedCount): int
    {
        if ($requestedCount > 0) {
            return min(20, $requestedCount);
        }
        $configured = RuntimeSettingResolver::getInt('auth.mfa_recovery_code_count', $this->pdo, null, 20);

        return max(4, min(20, $configured));
    }

    private function normalizeCode(string $code): string
    {
        return strtoupper(str_replace(['-', ' '], '', trim($code)));
    }

    private function hashRecoveryCode(int $userId, string $normalized, ?string $binaryKey = null): string
    {
        $key = $binaryKey ?? $this->resolvePrimaryKey();
        $message = 'mfa_recovery:' . $this->tableCodes . ':' . $userId . ':' . $normalized;

        return hash_hmac('sha256', $message, $key);
    }

    /** @return list<string> */
    private function candidateHashes(int $userId, string $normalized): array
    {
        $hashes = [$this->hashRecoveryCode($userId, $normalized)];
        foreach (AppSecretKeyResolver::resolvePreviousKeys() as $prevMasterKey) {
            $trimmed = trim($prevMasterKey);
            if ($trimmed !== '') {
                $prevBinary = hash_hkdf('sha256', $trimmed, 32, self::HKDF_DOMAIN_INFO);
                $hashes[] = $this->hashRecoveryCode($userId, $normalized, $prevBinary);
            }
        }
        if (strlen($normalized) === 10) {
            $hashes[] = hash('sha256', $normalized);
        }

        return array_values(array_unique($hashes));
    }

    private function resolvePrimaryKey(): string
    {
        return AppSecretKeyResolver::resolveDomainBinaryKey(
            domainInfo: self::HKDF_DOMAIN_INFO,
            dedicatedEnvKeys: ['AMMONLY_MFA_RECOVERY_KEY'],
            explicitKey: null,
            missingErrorMessage: 'MFA recovery HMAC key is not configured.'
        );
    }
}
