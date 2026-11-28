<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Audit\Domain\Repository\ActionAuditChainRepositoryInterface;
use App\Core\Audit\Infrastructure\Repository\SqlActionAuditChainRepository;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Tamper-Evident Keyed HMAC-SHA256 Hash-Chained Action Audit Service (`OWASP ASVS 5.0` V16 L3).
 *
 * Appends PII/secret-redacted action records atomically via {@see ActionAuditChainRepositoryInterface},
 * chaining each entry's `prev_hash` -> `record_hash` with canonical JSON HMAC-SHA256 encoding.
 *
 * @package App\Core\Audit\Application\Service
 */
final readonly class ActionAuditHashChainService
{
    public const string GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private ActionAuditChainRepositoryInterface $repository;
    private string $secretKey;

    public function __construct(
        PDO|ActionAuditChainRepositoryInterface $repositorySource,
        private PayloadSanitizer $sanitizer = new PayloadSanitizer(),
        ?string $secretKey = null,
    ) {
        $this->repository = $repositorySource instanceof PDO
            ? new SqlActionAuditChainRepository($repositorySource)
            : $repositorySource;
        $this->secretKey = AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-action-audit-chain-hmac-v1',
            dedicatedEnvKeys: ['AMMONLY_ACTION_AUDIT_HMAC_KEY', 'AMMONLY_AUDIT_HMAC_KEY'],
            explicitKey: $secretKey,
            missingErrorMessage: 'Action audit HMAC key is not configured and config/settings/security.php is missing.'
        );
    }

    /**
     * Atomically appends a hash-chained action audit record and returns the computed `record_hash`.
     *
     * @param array<string, mixed> $context Additional context (`ip_address`, `payload`, `request_id`).
     */
    public function recordAction(
        AppTier $tier,
        ApiPlane $plane,
        int $actorUserId,
        string $moduleName,
        string $actionName,
        ?int $recordId = null,
        array $context = [],
    ): string {
        $normalizedActorId = max(0, $actorUserId);
        $rawPayload = isset($context['payload'])
            ? (string) json_encode(
                $context['payload'],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            )
            : '{}';
        $redactedPayload = $this->sanitizer->sanitizePayload($rawPayload);
        $createdAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $ipAddress = (string) ($context['ip_address'] ?? '127.0.0.1');
        $requestId = isset($context['request_id']) && is_string($context['request_id'])
            ? $context['request_id']
            : null;
        $recordIdsJson = $recordId !== null ? (string) json_encode([$recordId]) : '[]';

        return $this->repository->appendChainedRecord(
            $tier,
            function (?string $latestHash) use (
                $tier,
                $plane,
                $normalizedActorId,
                $moduleName,
                $actionName,
                $recordIdsJson,
                $redactedPayload,
                $createdAt,
                $ipAddress,
                $requestId
            ): array {
                $prevHash = $latestHash ?? self::GENESIS_HASH;
                $recordHash = $this->hashSegments([
                    $prevHash,
                    $tier->tierId(),
                    $plane->value,
                    $normalizedActorId,
                    $moduleName,
                    $recordIdsJson,
                    $actionName,
                    $redactedPayload,
                    $createdAt,
                ]);

                return [
                    ':plane'      => $plane->value,
                    ':mod'        => $moduleName,
                    ':act'        => $actionName,
                    ':rids'       => $recordIdsJson,
                    ':payload'    => $redactedPayload,
                    ':uid'        => $normalizedActorId,
                    ':tid'        => $tier->tierId(),
                    ':ip'         => $ipAddress,
                    ':req_id'     => $requestId,
                    ':prev_hash'  => $prevHash,
                    ':rec_hash'   => $recordHash,
                    ':created_at' => $createdAt,
                ];
            }
        );
    }

    /**
     * Verifies cryptographic chain continuity (including genesis anchor at index 0)
     * across `{prefix}logs_audit_actions_records`.
     *
     * @return array{valid: bool, checked: int, broken_id: int|null}
     */
    public function verifyChainIntegrity(AppTier $tier, int $limit = 1000): array
    {
        $rows = $this->repository->fetchChainedRecords($tier, $limit);
        if ($rows === null) {
            return ['valid' => false, 'checked' => 0, 'broken_id' => null];
        }

        $expectedPrev = self::GENESIS_HASH;
        $checked = 0;

        foreach ($rows as $row) {
            $checked++;
            $actualHash = $this->validateRowChainLink($tier, $expectedPrev, $row);
            if ($actualHash === null) {
                return ['valid' => false, 'checked' => $checked, 'broken_id' => (int) ($row['id'] ?? 0)];
            }
            $expectedPrev = $actualHash;
        }

        return ['valid' => true, 'checked' => $checked, 'broken_id' => null];
    }

    /** @param array<string, mixed> $row */
    private function validateRowChainLink(
        AppTier $tier,
        string $expectedPrev,
        array $row,
    ): ?string {
        $rowPrev = (string) ($row['prev_hash'] ?? '');
        if (!hash_equals($expectedPrev, $rowPrev)) {
            return null;
        }
        $recomputed = $this->hashSegments([
            $rowPrev,
            (int) ($row['actor_tier_id'] ?? $tier->tierId()),
            (string) ($row['api_plane'] ?? 'user'),
            (int) ($row['actor_id'] ?? 0),
            (string) ($row['module_name'] ?? ''),
            (string) ($row['record_ids_json'] ?? '[]'),
            (string) ($row['action_name'] ?? ''),
            (string) ($row['payload_json'] ?? '{}'),
            (string) ($row['created_at'] ?? ''),
        ]);
        $actualHash = (string) ($row['record_hash'] ?? '');

        return hash_equals($recomputed, $actualHash) ? $actualHash : null;
    }

    /**
     * Computes keyed HMAC-SHA256 over canonical JSON-encoded tuple segments (unambiguous framing).
     *
     * @param list<int|string> $segments
     */
    private function hashSegments(array $segments): string
    {
        $canonical = json_encode(
            $segments,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return hash_hmac('sha256', $canonical, $this->secretKey);
    }
}
