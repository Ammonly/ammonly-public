<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Sync\Vault\Application\DTO\SystemVaultVerifyGrantDto;
use App\Core\Sync\Vault\Application\Security\ShareGrantEnvelopeSigner;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlPersistentShareGrantRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use PDO;

/**
 * Authoritative Share-Grant Lifecycle & Argon2id Verification Service on `Persistent` Tiers.
 *
 * Issues, revokes, and atomically verifies dedicated `AMMONLY-SHARE-v1` share grants
 * (`quote_sign`, `document_access`, `shared_form`, `order_tracking`, `newsletter_manage`,
 * `newsletter_confirm`, `inquiry_thread`) in `{prefix}core_ephemeral_share_grants` with
 * `SELECT ... FOR UPDATE` 5-attempt password lockout.
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class PersistentShareGrantService
{
    private const int MAX_PASSWORD_ATTEMPTS = 5;
    private const int LOCKOUT_SECONDS = 900;
    private const int MAX_INLINE_DOCUMENT_BYTES = 8_388_608;
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    private ShareGrantEnvelopeSigner $signer;
    private SqlPersistentShareGrantRepository $repo;

    public function __construct(
        PDO $pdo,
        ?ShareGrantEnvelopeSigner $signer = null,
        private ?string $storageRoot = null,
        ?SqlPersistentShareGrantRepository $repo = null,
    ) {
        $this->signer = $signer ?? new ShareGrantEnvelopeSigner();
        $this->repo = $repo ?? new SqlPersistentShareGrantRepository($pdo);
    }

    /**
     * Issues a new dedicated share grant on `$persistentTier` and returns its signed edge envelope.
     *
     * @param array<string, mixed> $spec
     * @return array{grant_uuid: string, grant_selector: string, envelope: string, expires_at: string}
     */
    public function issueShareGrant(AppTier $persistentTier, array $spec): array
    {
        $creds = ShareGrantEnvelopeSigner::generateGrantCredentials();
        $rawKind = (string) ($spec['grant_kind'] ?? 'document_access');
        $kind = in_array($rawKind, ShareGrantEnvelopeSigner::ALLOWED_GRANT_KINDS, true) ? $rawKind : 'document_access';
        $rawPassword = isset($spec['password']) ? trim((string) $spec['password']) : '';
        $requiresPw = $rawPassword !== '';
        $pwHash = $requiresPw ? password_hash($rawPassword, PASSWORD_ARGON2ID) : null;
        $expUnix = time() + max(60, (int) ($spec['expires_in_seconds'] ?? 86400));
        $expMicro = gmdate(self::TS_MICRO, $expUnix);
        $now = gmdate(self::TS_MICRO);
        $grantUuid = self::generateUuidV4();
        $actions = is_array($spec['allowed_actions'] ?? null) && $spec['allowed_actions'] !== []
            ? array_values(array_map('strval', $spec['allowed_actions']))
            : ['view'];
        $actionsJson = json_encode($actions, JSON_UNESCAPED_SLASHES) ?: '["view"]';
        $resPayloadJson = null;
        if (is_array($spec['resource_payload'] ?? null)) {
            $encodedPayload = json_encode($spec['resource_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $resPayloadJson = is_string($encodedPayload) ? $encodedPayload : null;
        }

        $this->repo->insertShareGrant($persistentTier, [
            ':gu'   => $grantUuid,
            ':gs'   => $creds['selector'],
            ':vh'   => $creds['verifier_hash'],
            ':rpw'  => $requiresPw ? 1 : 0,
            ':pwh'  => $pwHash,
            ':gk'   => $kind,
            ':tt'   => trim((string) ($spec['target_tier'] ?? AppTier::shop()->value)),
            ':tm'   => strtolower(trim((string) ($spec['target_module'] ?? $kind))),
            ':trid' => max(0, (int) ($spec['target_record_id'] ?? 0)),
            ':rpj'  => $resPayloadJson,
            ':act'  => $actionsJson,
            ':mu'   => isset($spec['max_uses']) && (int) $spec['max_uses'] > 0 ? (int) $spec['max_uses'] : null,
            ':ttl'  => max(60, min(7200, (int) ($spec['lease_ttl_seconds'] ?? 900))),
            ':exp'  => $expMicro,
            ':cb'   => isset($spec['created_by']) ? (int) $spec['created_by'] : 0,
            ':cat'  => $now,
            ':uat'  => $now,
        ]);

        return [
            'grant_uuid'     => $grantUuid,
            'grant_selector' => $creds['selector'],
            'envelope'       => $this->signer->signEnvelope(
                $creds['selector'],
                $creds['verifier'],
                $expUnix,
                $kind,
                $requiresPw
            ),
            'expires_at'     => $expMicro,
        ];
    }

    public function revokeShareGrant(AppTier $persistentTier, string $grantSelector): bool
    {
        return $this->repo->revokeBySelector($persistentTier, $grantSelector);
    }

    /**
     * Atomically verifies a grant + optional Argon2id password under `FOR UPDATE` and extracts its resource.
     *
     * @return array{verified: bool, denial_reason: ?string, lease_ttl_seconds?: int, resource?: array<string, mixed>}
     */
    public function verifyGrantAndExtractResource(AppTier $persistentTier, SystemVaultVerifyGrantDto $dto): array
    {
        if (!$this->repo->grantsTableExists($persistentTier)) {
            return ['verified' => false, 'denial_reason' => 'grant_not_found'];
        }

        return $this->repo->runInTransaction(
            fn(): array => $this->evaluateLockedGrantRow($persistentTier, $dto)
        );
    }

    /**
     * @return array{verified: bool, denial_reason: ?string, lease_ttl_seconds?: int, resource?: array<string, mixed>}
     */
    private function evaluateLockedGrantRow(AppTier $persistentTier, SystemVaultVerifyGrantDto $dto): array
    {
        $row = $this->repo->fetchGrantForUpdate($persistentTier, $dto->grantSelector);
        if ($row === null) {
            return ['verified' => false, 'denial_reason' => 'grant_not_found'];
        }

        $denial = $this->checkGrantLifecycleAndVerifier($row, $dto->tokenVerifier)
            ?? $this->verifyOptionalPasswordAndUpdateAttempts($persistentTier, $row, $dto);
        if ($denial !== null) {
            return ['verified' => false, 'denial_reason' => $denial];
        }

        $resource = $this->extractTargetResourcePayload($persistentTier, $row);

        return $resource !== null
            ? [
                'verified'          => true,
                'denial_reason'     => null,
                'lease_ttl_seconds' => max(60, (int) ($row['lease_ttl_seconds'] ?? 900)),
                'resource'          => $resource,
            ]
            : ['verified' => false, 'denial_reason' => 'target_not_found'];
    }

    /** @param array<string, mixed> $row */
    private function checkGrantLifecycleAndVerifier(array $row, string $rawVerifier): ?string
    {
        $now = gmdate(self::TS_MICRO);
        $expectedHash = (string) ($row['token_verifier_hash'] ?? '');
        $actualHash = hash('sha256', trim($rawVerifier));
        $maxUses = isset($row['max_uses']) && (int) $row['max_uses'] > 0 ? (int) $row['max_uses'] : null;
        $lockedUntil = is_string($row['locked_until'] ?? null) ? trim((string) $row['locked_until']) : '';

        return match (true) {
            $expectedHash === '' || !hash_equals($expectedHash, $actualHash) => 'invalid_verifier',
            (int) ($row['special_access'] ?? 0) !== 1 || $row['revoked_at'] !== null => 'grant_revoked',
            (string) ($row['expires_at'] ?? '') <= $now => 'grant_expired',
            $maxUses !== null && (int) ($row['used_count'] ?? 0) >= $maxUses => 'grant_exhausted',
            $lockedUntil !== '' && $lockedUntil > $now => 'password_locked',
            default => null,
        };
    }

    /** @param array<string, mixed> $row */
    private function verifyOptionalPasswordAndUpdateAttempts(
        AppTier $persistentTier,
        array $row,
        SystemVaultVerifyGrantDto $dto,
    ): ?string {
        if ((int) ($row['requires_password'] ?? 0) !== 1) {
            return null;
        }
        $plain = $dto->plainPassword;
        if (($plain === null || $plain === '') && $dto->passwordEnvelope !== null && $dto->passwordEnvelope !== '') {
            $plain = $this->signer->decryptPasswordEnvelope(
                $dto->passwordEnvelope,
                $dto->grantSelector,
                $dto->leaseUuid
            );
        }
        $storedArgon = (string) ($row['password_argon2_hash'] ?? '');
        $grantId = (int) $row['id'];
        if ($plain !== null && $plain !== '' && $storedArgon !== '' && password_verify($plain, $storedArgon)) {
            $this->repo->resetFailedPasswordAttempts($persistentTier, $grantId);

            return null;
        }

        $attempts = ((int) ($row['failed_password_attempts'] ?? 0)) + 1;
        $exhausted = $attempts >= self::MAX_PASSWORD_ATTEMPTS;
        $lockUntil = $exhausted ? gmdate(self::TS_MICRO, time() + self::LOCKOUT_SECONDS) : null;
        $this->repo->recordFailedPasswordAttempt($persistentTier, $grantId, $attempts, $lockUntil);

        return $exhausted ? 'password_locked' : 'invalid_password';
    }

    /**
     * @param array<string, mixed> $grantRow
     * @return array<string, mixed>|null
     */
    private function extractTargetResourcePayload(AppTier $persistentTier, array $grantRow): ?array
    {
        $kind = (string) ($grantRow['grant_kind'] ?? 'document_access');
        $targetMod = strtolower(trim((string) ($grantRow['target_module'] ?? '')));
        $targetId = (int) ($grantRow['target_record_id'] ?? 0);
        $targetRow = ($targetMod !== '' && $targetId > 0)
            ? $this->repo->fetchActiveTargetRecord($persistentTier, $targetMod, $targetId)
            : $this->extractInlineGrantResourceContent($grantRow);
        if ($targetRow === null) {
            return null;
        }

        if ($kind === 'inquiry_thread' && $targetId > 0) {
            $targetRow['messages'] = $this->repo->fetchPublicInquiryMessages($persistentTier, $targetId);
            unset($targetRow['requester_email'], $targetRow['requester_phone']);
        }
        unset($targetRow['password_hash'], $targetRow['api_key_hash'], $targetRow['mfa_secret']);
        $decodedActions = json_decode((string) ($grantRow['allowed_actions_json'] ?? '["view"]'), true);
        $payload = [
            'resource_uuid'    => (string) ($grantRow['grant_uuid'] ?? self::generateUuidV4()),
            'grant_selector'   => (string) $grantRow['grant_selector'],
            'grant_kind'       => $kind,
            'source_tier'      => $persistentTier->value,
            'source_module'    => $targetMod !== '' ? $targetMod : $kind,
            'source_record_id' => $targetId,
            'title'            => $this->resolveResourceTitle($targetRow, $targetMod ?: $kind, $targetId),
            'allowed_actions'  => is_array($decodedActions) ? $decodedActions : ['view'],
            'content'          => $targetRow,
        ];

        return $this->attachOptionalDocumentBlob($persistentTier, $targetRow, $payload);
    }

    /**
     * @param array<string, mixed> $grantRow
     * @return array<string, mixed>|null
     */
    private function extractInlineGrantResourceContent(array $grantRow): ?array
    {
        $rawJson = is_string($grantRow['resource_payload_json'] ?? null)
            ? trim($grantRow['resource_payload_json'])
            : '';
        $decoded = $rawJson !== '' ? json_decode($rawJson, true) : null;
        if (!is_array($decoded)) {
            return null;
        }
        unset(
            $decoded['email'],
            $decoded['first_name'],
            $decoded['last_name'],
            $decoded['contact_payload'],
            $decoded['ip_address'],
            $decoded['user_agent']
        );

        return $decoded;
    }

    /**
     * @param array<string, mixed> $targetRow
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function attachOptionalDocumentBlob(AppTier $tier, array $targetRow, array $payload): array
    {
        $rawRel = '';
        foreach (['file_path', 'storage_path', 'relative_path'] as $pathCol) {
            if (is_string($targetRow[$pathCol] ?? null) && trim($targetRow[$pathCol]) !== '') {
                $rawRel = trim($targetRow[$pathCol]);
                break;
            }
        }
        if ($rawRel === '') {
            return $payload;
        }
        $root = rtrim($this->storageRoot ?? InstanceConfigPaths::rootDir(), '/\\');
        foreach ([$root . '/storage/' . $tier->folderName(), $root . '/storage'] as $baseDir) {
            $safe = SafeStoragePathResolver::resolve($baseDir, $rawRel);
            if ($safe !== null && is_file($safe) && filesize($safe) <= self::MAX_INLINE_DOCUMENT_BYTES) {
                $bytes = file_get_contents($safe);
                if (is_string($bytes)) {
                    $payload['_vault_blob_base64'] = base64_encode($bytes);
                    $payload['_vault_filename'] = basename($safe);
                    $payload['file_size_bytes'] = strlen($bytes);
                    $payload['mime_type'] = (string) ($targetRow['mime_type'] ?? 'application/octet-stream');
                }
                break;
            }
        }

        return $payload;
    }

    /** @param array<string, mixed> $row */
    private function resolveResourceTitle(array $row, string $mod, int $id): string
    {
        $titleCols = ['title', 'subject', 'quote_number', 'order_number', 'inquiry_number', 'document_name', 'name'];
        foreach ($titleCols as $col) {
            if (is_string($row[$col] ?? null) && trim($row[$col]) !== '') {
                return mb_substr(trim($row[$col]), 0, 255);
            }
        }

        return $id > 0 ? (ucfirst($mod) . ' #' . $id) : ucfirst(str_replace('_', ' ', $mod));
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
