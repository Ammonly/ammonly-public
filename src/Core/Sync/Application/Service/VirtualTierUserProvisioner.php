<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Sync\Domain\Repository\VirtualTierUserRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlVirtualTierUserRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Resolves or provisions `status = 'virtual'` user accounts in `Shop` (`s_mod_users_records`)
 * and `Helpdesk` (`h_mod_users_records`) with a 64-character cryptographically random password.
 *
 * Security invariants:
 * - `username` and `password_hash` are always `NOT NULL`.
 * - `status = 'virtual'` accounts cannot authenticate until explicitly claimed/activated.
 * - When `$isolateExistingActive` is true (unauthenticated guest submissions), an already
 *   verified `status = 'active'` account is never attached or mutated without authentication.
 * - Concurrent duplicate-key races (`SQLSTATE 23000`) re-query the winning row idempotently.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class VirtualTierUserProvisioner
{
    public const string STATUS_VIRTUAL = 'virtual';

    private VirtualTierUserRepositoryInterface $repository;

    public function __construct(VirtualTierUserRepositoryInterface|PDO $repository)
    {
        $this->repository = $repository instanceof VirtualTierUserRepositoryInterface
            ? $repository
            : new SqlVirtualTierUserRepository($repository);
    }

    /**
     * Resolves an existing tier user by email or provisions a new `virtual` user record.
     *
     * @param array{
     *     first_name?: string|null,
     *     last_name?: string|null,
     *     phone?: string|null,
     *     company_id?: int|null,
     *     contact_id?: int|null,
     *     company_name?: string|null,
     *     vat_id?: string|null,
     *     account_type?: string|null,
     *     locale?: string|null
     * } $attributes
     */
    public function resolveOrCreateVirtualUser(
        string|AppTier $tier,
        string $email,
        array $attributes = [],
        bool $isolateExistingActive = false,
    ): ?int {
        $cleanEmail = strtolower(trim($email));
        $tierObj = $tier instanceof AppTier ? $tier : AppTier::tryFromProfile(strtolower(trim($tier)));
        $isAllowedTier = $tierObj !== null && (
            $tierObj->hasCapability('cms')
            || $tierObj->descriptor()->exposesGuestPlane()
            || $tierObj->hasCapability('company_isolation')
        );
        if ($cleanEmail === '' || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false || !$isAllowedTier) {
            return null;
        }

        $table = $tierObj->usersTable();
        $columns = $this->repository->getUserTableColumns($table);
        if ($columns === []) {
            return null;
        }

        $existing = $this->repository->findUserByEmail($table, $columns, $cleanEmail);

        return $existing !== null
            ? $this->handleExistingUser($table, $columns, $existing, $attributes, $isolateExistingActive)
            : $this->insertVirtualUser($tierObj, $table, $columns, $cleanEmail, $attributes, $isolateExistingActive);
    }

    /**
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $attributes
     */
    private function handleExistingUser(
        string $table,
        array $columns,
        array $existing,
        array $attributes,
        bool $isolateExistingActive,
    ): ?int {
        $id = (int) ($existing['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $status = strtolower(trim((string) ($existing['status'] ?? 'active')));
        $isVirtualLike = in_array($status, [self::STATUS_VIRTUAL, 'unverified_guest'], true);
        if (!$isVirtualLike && $isolateExistingActive) {
            return null;
        }
        if ($isVirtualLike) {
            $this->backfillVirtualProfile($table, $columns, $id, $existing, $attributes);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $attributes
     */
    private function backfillVirtualProfile(
        string $table,
        array $columns,
        int $userId,
        array $existing,
        array $attributes,
    ): void {
        $fields = [];
        foreach (['first_name', 'last_name', 'phone'] as $strCol) {
            $incoming = trim((string) ($attributes[$strCol] ?? ''));
            $current = trim((string) ($existing[$strCol] ?? ''));
            if ($incoming !== '' && $current === '' && isset($columns[$strCol])) {
                $fields[$strCol] = $incoming;
            }
        }
        foreach (['company_id', 'contact_id'] as $intCol) {
            $incomingId = (int) ($attributes[$intCol] ?? 0);
            $currentId = (int) ($existing[$intCol] ?? 0);
            if ($incomingId > 0 && $currentId <= 0 && isset($columns[$intCol])) {
                $fields[$intCol] = $incomingId;
            }
        }
        if ($fields !== []) {
            $this->repository->updateUserFields($table, $userId, $fields);
        }
    }

    /**
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $attributes
     */
    private function insertVirtualUser(
        AppTier $tier,
        string $table,
        array $columns,
        string $email,
        array $attributes,
        bool $isolateExistingActive,
    ): ?int {
        $insertCols = $this->buildInsertPayload($tier, $table, $columns, $email, $attributes);

        try {
            return $this->repository->insertUser($table, $insertCols);
        } catch (PDOException $e) {
            if (!$this->isDuplicateKeyException($e)) {
                throw $e;
            }

            return $this->recoverFromDuplicateKeyRace(
                $table,
                $columns,
                $email,
                $insertCols,
                $attributes,
                $isolateExistingActive,
                $e
            );
        }
    }

    /**
     * @param array<string, mixed>      $columns
     * @param array<string, int|string> $insertCols
     * @param array<string, mixed>      $attributes
     */
    private function recoverFromDuplicateKeyRace(
        string $table,
        array $columns,
        string $email,
        array $insertCols,
        array $attributes,
        bool $isolateExistingActive,
        PDOException $originalException,
    ): ?int {
        $winner = $this->repository->findUserByEmail($table, $columns, $email);
        if ($winner !== null) {
            return $this->handleExistingUser($table, $columns, $winner, $attributes, $isolateExistingActive);
        }

        $insertCols['username'] = $this->generateRandomUsername($email);
        try {
            return $this->repository->insertUser($table, $insertCols);
        } catch (PDOException $retryError) {
            if (!$this->isDuplicateKeyException($retryError)) {
                throw $retryError;
            }
            $winnerAfterRetry = $this->repository->findUserByEmail($table, $columns, $email);
            if ($winnerAfterRetry !== null) {
                return $this->handleExistingUser(
                    $table,
                    $columns,
                    $winnerAfterRetry,
                    $attributes,
                    $isolateExistingActive
                );
            }

            throw $originalException;
        }
    }

    /**
     * @param array<string, mixed> $columns
     * @param array<string, mixed> $attributes
     * @return array<string, int|string>
     */
    private function buildInsertPayload(
        AppTier $tier,
        string $table,
        array $columns,
        string $email,
        array $attributes,
    ): array {
        $passwordHash = PasswordTimingEqualizer::hashRandomUnusable();
        $username = $this->allocateUniqueUsername($table, $email);

        $insertCols = ['username' => $username, 'email' => $email, 'password_hash' => $passwordHash];
        $useRepoDefaults = $this->repository instanceof SqlVirtualTierUserRepository;
        $defaultTierProfile = $tier === AppTier::from('cms') ? 1 : 2;
        $fallbackProfile = $useRepoDefaults ? null : $defaultTierProfile;
        $fallbackAccess = $useRepoDefaults ? null : 2;
        $optional = [
            'status'         => self::STATUS_VIRTUAL,
            'is_active'      => 1,
            'special_access' => 1,
            'first_name'     => $this->nullIfEmpty($attributes['first_name'] ?? null),
            'last_name'      => $this->nullIfEmpty($attributes['last_name'] ?? null),
            'phone'          => $this->nullIfEmpty($attributes['phone'] ?? null),
            'company_id'     => $this->positiveIntOrNull($attributes['company_id'] ?? null),
            'contact_id'     => $this->positiveIntOrNull($attributes['contact_id'] ?? null),
            'company_name'   => $this->nullIfEmpty($attributes['company_name'] ?? null),
            'vat_id'         => $this->nullIfEmpty($attributes['vat_id'] ?? null),
            'account_type'   => (string) ($attributes['account_type'] ?? 'b2c'),
            'locale'         => (string) ($attributes['locale'] ?? 'en'),
            'role'           => 'customer',
            'profile_id'     => $this->positiveIntOrNull($attributes['profile_id'] ?? null) ?? $fallbackProfile,
            'access_id'      => $this->positiveIntOrNull($attributes['access_id'] ?? null) ?? $fallbackAccess,
            'structure_id'   => $this->positiveIntOrNull($attributes['structure_id'] ?? null),
            'created_by'     => 1,
            'owner'          => 1,
        ];
        foreach ($optional as $col => $val) {
            if (isset($columns[$col]) && $val !== null) {
                $insertCols[$col] = $val;
            }
        }

        return $insertCols;
    }

    private function allocateUniqueUsername(string $table, string $email): string
    {
        $candidate = substr($email, 0, 64);
        if (!$this->repository->isUsernameTaken($table, $candidate)) {
            return $candidate;
        }

        return $this->generateRandomUsername($email);
    }

    private function generateRandomUsername(string $email): string
    {
        $local = preg_replace('/[^a-z0-9_.-]/', '', strtolower(explode('@', $email)[0])) ?: 'virtual';

        return substr($local, 0, 48) . '_' . bin2hex(random_bytes(4));
    }

    private function isDuplicateKeyException(PDOException $e): bool
    {
        $code = (string) $e->getCode();
        $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : '';

        return $code === '23000' || $sqlState === '23000';
    }

    private function nullIfEmpty(mixed $val): ?string
    {
        $trimmed = is_scalar($val) ? trim((string) $val) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    private function positiveIntOrNull(mixed $val): ?int
    {
        $int = is_numeric($val) ? (int) $val : 0;

        return $int > 0 ? $int : null;
    }
}
