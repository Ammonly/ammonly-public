<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\MfaTotpService;
use App\Core\Security\Mfa\MfaTotpServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Domain\Repository\UserMfaRecoveryCodeRepositoryInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserMfaRecoveryCodeRepository;
use PDO;

/**
 * Dedicated application service for managing single-use MFA recovery backup codes.
 *
 * @package App\Modules\User\Application\Service
 */
final readonly class UserMfaRecoveryCodeService
{
    private MfaTotpServiceInterface $totpService;
    private UserMfaRecoveryCodeRepositoryInterface $repository;

    /**
     * UserMfaRecoveryCodeService constructor.
     *
     * @param PDO|UserMfaRecoveryCodeRepositoryInterface $storage     Repository contract or PDO connection.
     * @param MfaTotpServiceInterface|null               $totpService Optional TOTP service engine.
     * @param string|null                                $tableCodes  Database table name when passing PDO.
     */
    public function __construct(
        PDO|UserMfaRecoveryCodeRepositoryInterface $storage,
        ?MfaTotpServiceInterface $totpService = null,
        ?string $tableCodes = null
    ) {
        $this->totpService = $totpService ?? new MfaTotpService();
        $resolvedTable = $tableCodes ?? AppTier::crm()->moduleSubTable('user_mfa_recovery_codes');
        $this->repository = $storage instanceof UserMfaRecoveryCodeRepositoryInterface
            ? $storage
            : new SqlUserMfaRecoveryCodeRepository($storage, $resolvedTable);
    }

    /**
     * Checks if user already has unused recovery codes.
     */
    public function hasExistingCodes(int $userId): bool
    {
        return $this->repository->hasUnusedCodes($userId);
    }

    /**
     * Generates a fresh batch of recovery codes and persists SHA-256 hashes.
     *
     * @return list<string> Plaintext recovery codes for one-time display.
     */
    public function generateAndStoreCodes(int $userId, int $count = 8): array
    {
        $plainCodes = array_values($this->totpService->generateRecoveryCodes($count));
        $hashes = array_map(
            static fn(string $code): string => hash('sha256', strtoupper(str_replace('-', '', $code))),
            $plainCodes
        );
        $this->repository->storeCodeHashes($userId, $hashes);

        return $plainCodes;
    }

    /**
     * Atomically invalidates all existing recovery codes for the user and generates a fresh batch.
     *
     * @return list<string> Plaintext recovery codes for one-time display.
     */
    public function regenerateCodes(int $userId, int $count = 8): array
    {
        $plainCodes = array_values($this->totpService->generateRecoveryCodes($count));
        $hashes = array_map(
            static fn(string $code): string => hash('sha256', strtoupper(str_replace('-', '', $code))),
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
        $normalized = strtoupper(str_replace(['-', ' '], '', $code));
        if (strlen($normalized) !== 10 || !ctype_xdigit($normalized)) {
            return false;
        }

        return $this->repository->consumeCodeHash($userId, hash('sha256', $normalized));
    }
}
