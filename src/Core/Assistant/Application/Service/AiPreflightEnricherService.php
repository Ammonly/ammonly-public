<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Assistant\Application\Schema\DefaultAiSchemaFactory;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Enriches AI Dry-Run proposals with anti-TOCTOU snapshot hashes, duplicate-field / duplicate-record
 * preflight checks, UIType explanations, contextual follow-up options, and post-read proactive hints.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiPreflightEnricherService
{
    public function __construct(
        private PDO $pdo,
        private TierApiClientInterface $apiClient,
    ) {
    }

    /**
     * Verifies BOLA read access on target record (for `PUT`/`DELETE`) and computes SHA-256 snapshot hash.
     */
    public function computeRecordSnapshotHash(AppTier $targetTier, string $moduleName, int $recordId): string
    {
        $normalized = $this->fetchAuthorizedRecord($targetTier, $moduleName, $recordId);
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Resolves server-authoritative target identity, anti-TOCTOU snapshot hash, and field-level diff rows (`#171`).
     *
     * @param array<string, mixed> $payload
     * @return array{
     *     snapshot_hash: ?string,
     *     target_label: string,
     *     changes: list<array{field: string, old_value: ?string, new_value: string}>
     * }
     */
    public function inspectTargetRecordAndDiff(
        AppTier $targetTier,
        string $moduleName,
        string $method,
        ?int $recordId,
        array $payload,
    ): array {
        if ($method === 'POST') {
            return [
                'snapshot_hash' => null,
                'target_label'  => 'NEW ' . $moduleName,
                'changes'       => $this->buildFieldDiffRows([], $payload),
            ];
        }
        if ($recordId === null || $recordId <= 0) {
            throw AiCopilotException::policyDenied('Valid positive record ID is required for update/delete.');
        }

        $liveRecord = $this->fetchAuthorizedRecord($targetTier, $moduleName, $recordId);
        $sorted = $liveRecord;
        ksort($sorted);
        $snapshotHash = hash('sha256', (string) json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $title = $this->extractRecordDisplayTitle($liveRecord);
        $targetLabel = $title !== ''
            ? sprintf('%s #%d — %s', $moduleName, $recordId, $title)
            : sprintf('%s #%d', $moduleName, $recordId);
        $changes = $method === 'DELETE'
            ? [['field' => 'record', 'old_value' => $targetLabel, 'new_value' => 'DELETE']]
            : $this->buildFieldDiffRows($liveRecord, $payload);

        return [
            'snapshot_hash' => $snapshotHash,
            'target_label'  => $targetLabel,
            'changes'       => $changes,
        ];
    }

    /** @return array<string, mixed> */
    private function fetchAuthorizedRecord(AppTier $targetTier, string $moduleName, int $recordId): array
    {
        if ($recordId <= 0) {
            throw AiCopilotException::policyDenied('Valid positive record ID is required for update/delete.');
        }
        $resp = $this->apiClient->get($targetTier, "/api/v1/records/{$moduleName}/{$recordId}");
        if (!$resp->isSuccessful() || $resp->data === []) {
            throw AiCopilotException::policyDenied(
                sprintf('Target record #%d in "%s" is not accessible for your account.', $recordId, $moduleName),
                'ai_bola_denied'
            );
        }

        return is_array($resp->data['record'] ?? null) ? $resp->data['record'] : $resp->data;
    }

    /** @param array<string, mixed> $record */
    private function extractRecordDisplayTitle(array $record): string
    {
        $fullName = trim(((string) ($record['first_name'] ?? '')) . ' ' . ((string) ($record['last_name'] ?? '')));
        if ($fullName !== '') {
            return mb_substr($fullName, 0, 80, 'UTF-8');
        }
        foreach (['name', 'subject', 'title', 'label', 'username', 'email', 'code'] as $col) {
            $val = isset($record[$col]) && is_scalar($record[$col]) ? trim((string) $record[$col]) : '';
            if ($val !== '') {
                return mb_substr($val, 0, 80, 'UTF-8');
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $liveRecord
     * @param array<string, mixed> $payload
     * @return list<array{field: string, old_value: ?string, new_value: string}>
     */
    private function buildFieldDiffRows(array $liveRecord, array $payload): array
    {
        $rows = [];
        foreach (array_slice($payload, 0, 15, true) as $field => $newVal) {
            $fieldKey = trim((string) $field);
            if ($fieldKey === '') {
                continue;
            }
            $oldFormatted = array_key_exists($fieldKey, $liveRecord)
                ? $this->formatDiffValue($liveRecord[$fieldKey])
                : null;
            $rows[] = [
                'field'     => $fieldKey,
                'old_value' => $oldFormatted,
                'new_value' => $this->formatDiffValue($newVal),
            ];
        }

        return $rows;
    }

    private function formatDiffValue(mixed $val): string
    {
        if ($val === null || $val === '') {
            return '—';
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        $raw = is_scalar($val)
            ? trim((string) $val)
            : (string) json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_substr($raw !== '' ? $raw : '—', 0, 120, 'UTF-8');
    }

    /**
     * Builds preflight duplicate warnings, UIType hints, and optional follow-up checkboxes for a mutation.
     *
     * @param array<string, mixed> $mutation
     * @return array{warnings: list<string>, follow_ups: list<array<string, mixed>>, uitype_info: ?string}
     */
    public function enrichMutationProposal(
        AppTier $targetTier,
        AiHardPolicy $policy,
        array $mutation,
    ): array {
        $module = strtolower(trim((string) ($mutation['module'] ?? '')));
        $method = strtoupper(trim((string) ($mutation['http_method'] ?? 'POST')));
        $payload = is_array($mutation['payload'] ?? null) ? $mutation['payload'] : [];

        $warnings = [];
        $followUps = [];
        $uiTypeInfo = null;

        if ($module === 'system_fields' && $method === 'POST') {
            $uiId = (int) ($payload['uitype_id'] ?? $mutation['suggested_uitype_id'] ?? 1001);
            $catalog = DefaultAiSchemaFactory::uiTypeReferenceCatalog();
            $uiLabel = $catalog[$uiId] ?? 'Custom UIType';
            $uiTypeInfo = sprintf('UIType %d — %s', $uiId, $uiLabel);
            if ($policy->enableDuplicatePreflight) {
                $warnings = [...$warnings, ...$this->detectSimilarFields($targetTier, $payload)];
            }
        } elseif (
            $policy->enableDuplicatePreflight
            && $method === 'POST'
            && in_array($module, ['contacts', 'companies'], true)
        ) {
            $warnings = [...$warnings, ...$this->detectDuplicateDirectoryRecords($targetTier, $module, $payload)];
        }

        if (
            $policy->enableContextualFollowUps
            && $method === 'POST'
            && ($module === 'comments' || !empty($mutation['ask_calendar_entry']))
        ) {
            $followUps[] = [
                'code'            => 'create_calendar_followup',
                'translation_key' => 'ai_copilot.followup.calendar',
                'label'           => 'Also create a follow-up entry in Calendar (+1 business day, 30 min)',
                'default_checked' => false,
            ];
        }

        return [
            'warnings'    => $warnings,
            'follow_ups'  => $followUps,
            'uitype_info' => $uiTypeInfo,
        ];
    }

    /**
     * Evaluates non-intrusive post-read proactive hints (e.g. 0 planned calendar events for a company/contact).
     *
     * @param array<string, mixed> $querySpec
     * @param array<string, mixed> $observation
     * @return list<string>
     */
    public function evaluatePostReadHints(
        AppTier $targetTier,
        AiHardPolicy $policy,
        array $querySpec,
        array $observation,
    ): array {
        $module = strtolower(trim((string) ($querySpec['module'] ?? '')));
        $recordId = isset($querySpec['record_id']) ? (int) $querySpec['record_id'] : 0;
        $eligible = $policy->enableProactivePostRead
            && !$targetTier->isStorefront()
            && $recordId > 0
            && $observation !== []
            && in_array($module, ['companies', 'contacts', 'opportunities'], true);
        if (!$eligible) {
            return [];
        }

        $calResp = $this->apiClient->get($targetTier, '/api/v1/records/calendar', ['limit' => 5]);
        $items = $this->extractRowsFromResponse($calResp);
        if ($items === null || $this->hasPlannedEvent($items)) {
            return [];
        }

        return ['No planned Calendar follow-up events found — you can ask AI Copilot to schedule a call or task.'];
    }

    /** @param list<mixed> $items */
    private function hasPlannedEvent(array $items): bool
    {
        foreach ($items as $ev) {
            if (is_array($ev) && (($ev['status'] ?? '') === 'planned')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<mixed>|null
     */
    private function extractRowsFromResponse(TierApiResponse $resp): ?array
    {
        if (!$resp->isSuccessful()) {
            return null;
        }
        $rows = $resp->data['records'] ?? ($resp->data['items'] ?? null);

        return is_array($rows) ? array_values($rows) : null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function detectSimilarFields(AppTier $targetTier, array $payload): array
    {
        $candKey = strtolower(trim((string) ($payload['field_key'] ?? '')));
        $candLabel = strtolower(trim((string) ($payload['label'] ?? '')));
        $modId = (int) ($payload['module_id'] ?? 0);
        $fldTable = $targetTier->prefix() . 'core_field_records';
        $hasFieldCol = SqlTableSchemaHelper::hasColumn($this->pdo, $fldTable, 'field_key');
        if (($candKey === '' && $candLabel === '') || !$hasFieldCol) {
            return [];
        }

        $quoted = SqlIdentifierValidator::quote($fldTable);
        $sql = $modId > 0
            ? "SELECT `field_key`, `label`, `uitype_id` FROM {$quoted} WHERE `module_id` = :mid LIMIT 150"
            : "SELECT `field_key`, `label`, `uitype_id` FROM {$quoted} LIMIT 150";
        $stmt = $this->pdo->prepare($sql);
        if ($modId > 0) {
            $stmt->bindValue(':mid', $modId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $similar = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingKey = strtolower((string) ($row['field_key'] ?? ''));
            $existingLabel = strtolower((string) ($row['label'] ?? ''));
            if (
                ($candKey !== '' && ($existingKey === $candKey || levenshtein($candKey, $existingKey) <= 2))
                || ($candLabel !== '' && $existingLabel === $candLabel)
            ) {
                $similar[] = sprintf(
                    'Similar field already exists: "%s" (%s, UIType %d).',
                    (string) $row['field_key'],
                    (string) $row['label'],
                    (int) ($row['uitype_id'] ?? 1001)
                );
            }
        }

        return array_slice($similar, 0, 3);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function detectDuplicateDirectoryRecords(AppTier $targetTier, string $module, array $payload): array
    {
        $filterCol = 'name';
        $needle = '';
        foreach (['email', 'tax_identifier', 'name', 'last_name'] as $candidateCol) {
            $val = trim((string) ($payload[$candidateCol] ?? ''));
            if (strlen($val) >= 3) {
                $filterCol = $candidateCol;
                $needle = $val;
                break;
            }
        }
        if ($needle === '') {
            return [];
        }
        $resp = $this->apiClient->get($targetTier, '/api/v1/records/' . $module, [
            'filter_' . $filterCol => $needle,
            'limit'                => 3,
        ]);
        $rows = $this->extractRowsFromResponse($resp) ?? [];
        if ($rows === []) {
            return [];
        }

        return [
            sprintf(
                'Found %d existing %s record(s) matching "%s" — verify before creating a duplicate.',
                count($rows),
                $module,
                $needle
            ),
        ];
    }
}
