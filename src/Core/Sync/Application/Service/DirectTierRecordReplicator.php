<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\RecordSyncAuditRepositoryInterface;
use Exception;

/**
 * Direct cross-tier record replicator with strict FK identity-map translation and privacy guards.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class DirectTierRecordReplicator
{
    private const array DIRECT_EXCLUDED_COLUMNS = [
        'id', 'created_at', 'updated_at', 'owner', 'owner_type', 'created_by',
        'updated_by', 'co_owners', 'shared_with', 'is_superuser', 'password',
        'password_hash', 'mfa_secret', 'mfa_recovery_codes', 'backup_codes',
        'session_token', 'recovery_token', 'activation_token', 'reset_token',
        'remember_token', 'api_key', 'api_secret', 'access_token', 'refresh_token',
        'auth_token', 'secret_key', 'private_key', 'signing_key',
        'is_private', 'internal_note', 'internal_cost', 'cost',
    ];

    private const array RELATIONAL_FK_MAP = [
        'company_id'  => 'companies',
        'contact_id'  => 'contacts',
        'contract_id' => 'contracts',
        'ticket_id'   => 'tickets',
        'project_id'  => 'projects',
        'partner_id'  => 'partners',
    ];

    private const array POLYMORPHIC_REF_FIELDS = ['related_party_ref', 'process_ref', 'subprocess_ref'];

    public function __construct(
        private RecordSyncAuditRepositoryInterface $auditRepo,
        private SyncRecordIdMapperService $idMapper,
    ) {
    }

    /**
     * Performs safe direct replication between CRM and Helpdesk tiers.
     *
     * @return array<string, mixed>
     */
    public function replicate(string $srcTier, string $moduleName, int $srcId): array
    {
        $dstTier = $srcTier === 'crm' ? 'helpdesk' : 'crm';
        $srcMeta = $this->idMapper->resolveModuleMetadata($srcTier, $moduleName);
        $dstMeta = $this->idMapper->resolveModuleMetadata($dstTier, $moduleName);

        [$srcRow, $payload, $skipReason] = $this->prepareValidatedReplication(
            $srcTier,
            $dstTier,
            $moduleName,
            $srcMeta['table_name'],
            $dstMeta['table_name'],
            $srcId
        );
        if ($skipReason !== null || $srcRow === null) {
            return ['status' => 'skipped', 'reason' => $skipReason ?? 'Skipped'];
        }

        $existingTargetId = $this->idMapper->resolveTargetRecordId($srcTier, $moduleName, $srcId, $dstTier, $moduleName)
            ?? 0;
        $ctx = ['src' => $srcTier, 'dst' => $dstTier, 'mod' => $moduleName, 'src_id' => $srcId];

        try {
            return SyncExecutionContext::runSuppressed(
                fn(): array => $this->executeDirectUpsertAndAudit(
                    $dstMeta['table_name'],
                    $existingTargetId,
                    $payload,
                    $srcRow,
                    $ctx
                )
            );
        } catch (Exception $e) {
            error_log('[DirectTierRecordReplicator] ' . $e->getMessage());

            return ['status' => 'failed', 'error' => 'Direct record synchronization failed.'];
        }
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>, 2: string|null}
     */
    private function prepareValidatedReplication(
        string $srcTier,
        string $dstTier,
        string $moduleName,
        string $srcTable,
        string $dstTable,
        int $srcId,
    ): array {
        [$srcRow, $copyCols, $skipReason] = $this->prepareDirectReplicationColumns($srcTable, $dstTable, $srcId);
        if ($skipReason !== null || $srcRow === null) {
            return [null, [], $skipReason ?? 'Skipped'];
        }
        if ($this->isBlockedFromExternalTier($dstTier, $srcRow)) {
            return [null, [], 'Internal or private record blocked from external tier.'];
        }

        [$payload, $fkError] = $this->buildSafeReplicationPayload($srcTier, $dstTier, $moduleName, $srcRow, $copyCols);

        return ($fkError !== null || $payload === [])
            ? [null, [], $fkError ?? 'No safe columns to replicate.']
            : [$srcRow, $payload, null];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $srcRow
     * @param array{src: string, dst: string, mod: string, src_id: int} $ctx
     * @return array<string, mixed>
     */
    private function executeDirectUpsertAndAudit(
        string $dstTable,
        int $existingTargetId,
        array $payload,
        array $srcRow,
        array $ctx,
    ): array {
        $upserted = $this->auditRepo->upsertTargetRecord($dstTable, $existingTargetId, $payload);
        $targetId = $upserted['target_id'];
        $op = $upserted['operation'];

        if ($targetId > 0) {
            $dto = new SyncIdentityMapPayloadDto(
                1,
                $ctx['src'],
                $ctx['mod'],
                $ctx['src_id'],
                $ctx['dst'],
                $ctx['mod'],
                $targetId
            );
            $this->idMapper->recordFullMapping($dto, $srcRow, $payload);
            $this->auditRepo->recordMonitorAudit(
                $ctx['src'],
                $ctx['dst'],
                $ctx['mod'],
                $ctx['src_id'],
                $targetId,
                $op
            );
        }

        return ['status' => 'success', 'target_id' => $targetId, 'operation' => $op];
    }

    /** @param array<string, mixed> $srcRow */
    private function isBlockedFromExternalTier(string $dstTier, array $srcRow): bool
    {
        if (!in_array($dstTier, ['helpdesk', 'shop'], true)) {
            return false;
        }
        $visibility = strtolower(trim((string) ($srcRow['visibility'] ?? '')));
        $isPrivate = (int) ($srcRow['is_internal'] ?? 0) === 1
            || (int) ($srcRow['is_private'] ?? 0) === 1
            || in_array($visibility, ['private', 'internal'], true);
        $isHidden = array_key_exists('special_access', $srcRow) && (int) $srcRow['special_access'] !== 1;

        return $isPrivate || $isHidden;
    }

    /** @return array{0: array<string, mixed>|null, 1: list<string>, 2: string|null} */
    private function prepareDirectReplicationColumns(string $srcTable, string $dstTable, int $srcId): array
    {
        $srcRow = $this->auditRepo->fetchTableRow($srcTable, $srcId);
        if ($srcRow === null) {
            return [null, [], 'Source record not found'];
        }
        $dstCols = $this->auditRepo->getTableColumns($dstTable);
        if ($dstCols === []) {
            return [null, [], 'Target table unavailable'];
        }
        $copyCols = array_values(array_filter(
            $dstCols,
            static fn(string $c): bool => !in_array(strtolower($c), self::DIRECT_EXCLUDED_COLUMNS, true)
                && array_key_exists($c, $srcRow)
        ));

        return $copyCols !== [] ? [$srcRow, $copyCols, null] : [null, [], 'No shared columns'];
    }

    /**
     * @param array<string, mixed> $srcRow
     * @param list<string>         $copyCols
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function buildSafeReplicationPayload(
        string $srcTier,
        string $dstTier,
        string $moduleName,
        array $srcRow,
        array $copyCols
    ): array {
        $payload = [];
        foreach ($copyCols as $col) {
            $payload[$col] = $srcRow[$col];
        }
        $fkError = $this->translateDirectForeignKeys($payload, $srcTier, $dstTier, $moduleName);
        if ($fkError !== null) {
            return [[], $fkError];
        }
        $this->translateDirectPolymorphicFields($payload, $srcTier, $dstTier);
        if ($dstTier === 'helpdesk' && $moduleName === 'comments' && in_array('is_internal', $copyCols, true)) {
            $payload['is_internal'] = 0;
        }

        return [$payload, null];
    }

    /** @param array<string, mixed> $payload */
    private function translateDirectForeignKeys(
        array &$payload,
        string $srcTier,
        string $dstTier,
        string $moduleName,
    ): ?string {
        foreach (self::RELATIONAL_FK_MAP + ['parent_id' => $moduleName] as $field => $relModule) {
            $error = $this->translateSingleDirectFk($payload, $field, $relModule, $srcTier, $dstTier, $moduleName);
            if ($error !== null) {
                return $error;
            }
        }

        return $this->translateTargetModuleReference($payload, $srcTier, $dstTier);
    }

    /** @param array<string, mixed> $payload */
    private function translateSingleDirectFk(
        array &$payload,
        string $field,
        string $relModule,
        string $srcTier,
        string $dstTier,
        string $moduleName,
    ): ?string {
        $srcFkId = array_key_exists($field, $payload) && is_numeric($payload[$field]) ? (int) $payload[$field] : 0;
        if ($srcFkId <= 0) {
            return null;
        }
        $mapped = $this->idMapper->resolveTargetRecordId($srcTier, $relModule, $srcFkId, $dstTier, $relModule);
        if ($mapped !== null && $mapped > 0) {
            $payload[$field] = $mapped;

            return null;
        }
        unset($payload[$field]);
        $isMissingCompany = $field === 'company_id' && $dstTier === 'helpdesk' && $moduleName !== 'companies';
        $isMissingTicket = $field === 'ticket_id' && $moduleName !== 'tickets';

        return match (true) {
            $isMissingCompany => 'Required target company mapping not found.',
            $isMissingTicket  => 'Required target ticket mapping not found.',
            default           => null,
        };
    }

    /** @param array<string, mixed> $payload */
    private function translateTargetModuleReference(array &$payload, string $srcTier, string $dstTier): ?string
    {
        if (empty($payload['target_module']) || empty($payload['target_record_id'])) {
            return null;
        }
        $targetMod = trim((string) $payload['target_module']);
        $targetRecId = is_numeric($payload['target_record_id']) ? (int) $payload['target_record_id'] : 0;
        if ($targetMod === '' || $targetRecId <= 0) {
            unset($payload['target_record_id']);

            return null;
        }
        $mapped = $this->idMapper->resolveTargetRecordId($srcTier, $targetMod, $targetRecId, $dstTier, $targetMod);
        if ($mapped !== null && $mapped > 0) {
            $payload['target_record_id'] = $mapped;
        }

        return ($mapped !== null && $mapped > 0)
            ? null
            : sprintf('Required target %s mapping not found.', $targetMod);
    }

    /** @param array<string, mixed> $payload */
    private function translateDirectPolymorphicFields(array &$payload, string $srcTier, string $dstTier): void
    {
        foreach (self::POLYMORPHIC_REF_FIELDS as $field) {
            $val = $payload[$field] ?? null;
            if (!is_string($val) || !str_contains($val, ':')) {
                continue;
            }
            [$polyMod, $polyId] = explode(':', $val, 2);
            $mapped = (is_numeric($polyId) && (int) $polyId > 0)
                ? $this->idMapper->resolveTargetRecordId($srcTier, $polyMod, (int) $polyId, $dstTier, $polyMod)
                : null;
            if ($mapped !== null && $mapped > 0) {
                $payload[$field] = "{$polyMod}:{$mapped}";
            } else {
                unset($payload[$field]);
            }
        }
    }
}
