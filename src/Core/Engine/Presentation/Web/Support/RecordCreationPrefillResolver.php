<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/** Resolves initial record payload during creation, duplication, and cascading polymorphic relationship prefills. */
final readonly class RecordCreationPrefillResolver
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const array SUBPROCESS_MODULES = [
        'project_tasks', 'project_stages', 'tickets', 'quotes', 'orders', 'invoices',
    ];
    private const array PROCESS_MODULES = ['projects', 'contracts', 'opportunities', 'campaigns'];
    private const array PARTY_MODULES = ['companies', 'partners', 'suppliers', 'contacts'];

    public function __construct(private CentralEngineApiController $engineApi) {}

    /** @return array<string, mixed> */
    public function resolveDuplicateInitialRecord(
        string $moduleName, ?int $duplicateFromId, PermissionContext $context,
    ): array {
        if ($duplicateFromId === null || $duplicateFromId <= 0) {
            return [];
        }
        try {
            $source = $this->engineApi->fetchRecord($moduleName, $duplicateFromId, $context);
            unset($source['id'], $source['created_at'], $source['updated_at'], $source['created_by']);
            if (isset($source['code']) && is_string($source['code'])) {
                $source['code'] .= '_copy';
            }
            foreach (['name', 'label'] as $nameCol) {
                if (isset($source[$nameCol]) && is_string($source[$nameCol])) {
                    $source[$nameCol] = $this->formatDuplicatedName($source[$nameCol]);
                }
            }
            foreach (['is_system', 'is_protected'] as $flagCol) {
                if (isset($source[$flagCol])) {
                    $source[$flagCol] = 0;
                }
            }
            $source['owner'] = $context->actorUserId;
            return $source;
        } catch (\Exception $e) {
            error_log('[RecordCreationPrefillResolver] Failed duplicate initial record: ' . $e->getMessage());
            return [];
        }
    }

    private function formatDuplicatedName(string $name): string
    {
        return preg_match('/^[a-z0-9_]+$/', $name) ? ($name . '_copy') : ($name . ' (Copy)');
    }

    /**
     * Resolves cascading polymorphic relation references and labels across all supported modules.
     *
     * @param array<string, mixed> $initialRecord
     * @param array<string, mixed> $queryParams
     */
    public function resolvePolymorphicPrefills(
        string            $moduleName,
        ?string           $sourceModule,
        ?int              $sourceId,
        array             &$initialRecord,
        array             $queryParams,
        PermissionContext $context,
    ): void {
        if (!ModuleMetadata::matchesBootstrapCapability($moduleName, 'polymorphic_prefill')) {
            return;
        }

        [$effMod, $effId] = $this->extractEffectiveSource($sourceModule, $sourceId, $initialRecord, $queryParams);
        if ($effMod === null || $effId <= 0) {
            return;
        }

        try {
            if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'single_relation_ref')) {
                $rec = $this->engineApi->fetchRecord($effMod, $effId, $context);
                $initialRecord['relation_ref'] = $effMod . ':' . $effId;
                $initialRecord['relation_ref_label'] = $this->extractDisplayLabel($effMod, $rec, $effId);
                return;
            }
            $hasContactSlot = ModuleMetadata::matchesBootstrapCapability($moduleName, 'calendar_events')
                || (ModuleMetadata::matchesBootstrapCapability($moduleName, 'activity_polymorphic')
                    && !ModuleMetadata::matchesBootstrapCapability($moduleName, 'duration_autocalc'));
            if (in_array($effMod, self::SUBPROCESS_MODULES, true)) {
                $this->cascadeSubprocessPrefill($effMod, $effId, $initialRecord, $context, $hasContactSlot);
            } elseif (in_array($effMod, self::PROCESS_MODULES, true)) {
                $this->cascadeProcessPrefill($effMod, $effId, $initialRecord, $context, $hasContactSlot);
            } elseif (in_array($effMod, self::PARTY_MODULES, true)) {
                $this->cascadePartyPrefill($effMod, $effId, $initialRecord, $context, $hasContactSlot);
            }
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $initialRecord
     * @param array<string, mixed> $queryParams
     * @return array{0: string|null, 1: int}
     */
    private function extractEffectiveSource(
        ?string $sourceModule,
        ?int $sourceId,
        array $initialRecord,
        array $queryParams,
    ): array {
        if ($sourceModule !== null && $sourceModule !== '' && ($sourceId ?? 0) > 0) {
            return [$sourceModule, (int) $sourceId];
        }
        foreach (['subprocess_ref', 'process_ref', 'contact_ref', 'related_party_ref', 'relation_ref'] as $refKey) {
            $refVal = (string) ($initialRecord[$refKey] ?? $queryParams[$refKey] ?? '');
            if ($refVal !== '' && str_contains($refVal, ':')) {
                [$rMod, $rIdStr] = explode(':', $refVal, 2);
                return [$rMod, (int) $rIdStr];
            }
        }

        return [null, 0];
    }

    /** @param array<string, mixed> $initialRecord */
    public function cascadeTaskPrefill(int $taskId, array &$initialRecord, PermissionContext $context): void
    {
        $this->cascadeSubprocessPrefill('project_tasks', $taskId, $initialRecord, $context, false);
    }

    /** @param array<string, mixed> $initialRecord */
    public function cascadeTicketPrefill(int $ticketId, array &$initialRecord, PermissionContext $context): void
    {
        $this->cascadeSubprocessPrefill('tickets', $ticketId, $initialRecord, $context, false);
    }

    /** @param array<string, mixed> $initialRecord */
    public function cascadeProjectOrContractPrefill(
        string $procMod,
        int $procId,
        array &$initialRecord,
        PermissionContext $context,
    ): void {
        $this->cascadeProcessPrefill($procMod, $procId, $initialRecord, $context, false);
    }

    /** @param array<string, mixed> $initialRecord */
    private function cascadeSubprocessPrefill(
        string $subMod,
        int $subId,
        array &$initialRecord,
        PermissionContext $context,
        bool $hasContactSlot,
    ): void {
        $sub = $this->engineApi->fetchRecord($subMod, $subId, $context);
        $initialRecord['subprocess_ref'] = $subMod . ':' . $subId;
        $initialRecord['subprocess_ref_label'] = $this->extractDisplayLabel($subMod, $sub, $subId);

        $processMap = [
            'project_id' => 'projects',
            'opportunity_id' => 'opportunities',
            'contract_id' => 'contracts',
            'campaign_id' => 'campaigns',
        ];
        foreach ($processMap as $fk => $pMod) {
            $pId = (int) ($sub[$fk] ?? 0);
            if ($pId > 0) {
                $this->cascadeProcessPrefill($pMod, $pId, $initialRecord, $context, $hasContactSlot);
                break;
            }
        }
        $this->cascadePartyAndContactFromRow($sub, $initialRecord, $context, $hasContactSlot);
    }

    /** @param array<string, mixed> $initialRecord */
    private function cascadeProcessPrefill(
        string $procMod,
        int $procId,
        array &$initialRecord,
        PermissionContext $context,
        bool $hasContactSlot,
    ): void {
        $record = $this->engineApi->fetchRecord($procMod, $procId, $context);
        $expectedRef = $procMod . ':' . $procId;
        if (empty($initialRecord['process_ref'])) {
            $initialRecord['process_ref'] = $expectedRef;
        }
        if (($initialRecord['process_ref'] ?? '') === $expectedRef && empty($initialRecord['process_ref_label'])) {
            $initialRecord['process_ref_label'] = $this->extractDisplayLabel($procMod, $record, $procId);
        }
        $this->cascadePartyAndContactFromRow($record, $initialRecord, $context, $hasContactSlot);
    }

    /** @param array<string, mixed> $initialRecord */
    public function cascadePartyPrefill(
        string            $partyMod,
        int               $partyId,
        array             &$initialRecord,
        PermissionContext $context,
        bool              $hasContactSlot = false,
    ): void {
        $party = $this->engineApi->fetchRecord($partyMod, $partyId, $context);
        $label = $this->extractDisplayLabel($partyMod, $party, $partyId);

        if ($partyMod === 'contacts' && $hasContactSlot) {
            if (empty($initialRecord['contact_ref'])) {
                $initialRecord['contact_ref'] = 'contacts:' . $partyId;
            }
            if (($initialRecord['contact_ref'] ?? '') === 'contacts:' . $partyId
                && empty($initialRecord['contact_ref_label'])) {
                $initialRecord['contact_ref_label'] = $label;
            }
            $companyId = (int) ($party['company_id'] ?? 0);
            if ($companyId > 0 && empty($initialRecord['related_party_ref'])) {
                $this->cascadePartyPrefill('companies', $companyId, $initialRecord, $context, $hasContactSlot);
            }
            return;
        }

        $expectedPartyRef = $partyMod . ':' . $partyId;
        if (empty($initialRecord['related_party_ref'])) {
            $initialRecord['related_party_ref'] = $expectedPartyRef;
        }
        if (($initialRecord['related_party_ref'] ?? '') === $expectedPartyRef
            && empty($initialRecord['related_party_ref_label'])) {
            $initialRecord['related_party_ref_label'] = $label;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $initialRecord
     */
    private function cascadePartyAndContactFromRow(
        array $row,
        array &$initialRecord,
        PermissionContext $context,
        bool $hasContactSlot,
    ): void {
        $contactId = (int) ($row['contact_id'] ?? 0);
        if ($contactId > 0 && $hasContactSlot && empty($initialRecord['contact_ref'])) {
            $this->cascadePartyPrefill('contacts', $contactId, $initialRecord, $context, true);
        }
        foreach (['company_id' => 'companies', 'partner_id' => 'partners', 'supplier_id' => 'suppliers'] as $fk => $m) {
            $pId = (int) ($row[$fk] ?? 0);
            if ($pId > 0 && empty($initialRecord['related_party_ref'])) {
                $this->cascadePartyPrefill($m, $pId, $initialRecord, $context, $hasContactSlot);
                break;
            }
        }
        if ($contactId > 0 && !$hasContactSlot && empty($initialRecord['related_party_ref'])) {
            $this->cascadePartyPrefill('contacts', $contactId, $initialRecord, $context, false);
        }
    }

    /** @param array<string, mixed> $row */
    private function extractDisplayLabel(string $mod, array $row, int $id): string
    {
        if ($mod === 'contacts') {
            $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
            return $full !== '' ? $full : ('#' . $id);
        }
        $candidates = [
            'task_name', 'stage_name', 'project_name', 'contract_name', 'opportunity_name',
            'campaign_name', 'company_name', 'partner_name', 'supplier_name',
            'name', 'subject', 'ticket_subject', 'title', 'order_number', 'quote_number', 'invoice_number',
        ];
        foreach ($candidates as $col) {
            $val = trim((string) ($row[$col] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        return '#' . $id;
    }

    /**
     * @param array<int, FieldMetadata>|array<string, mixed> $fields
     * @param array<string, mixed>                           $initialRecord
     * @param-out array<string, mixed>                       $initialRecord
     */
    public function resolveSourceRelationKey(
        ?string $sourceModule,
        ?int    $sourceId,
        array   $fields,
        array   &$initialRecord,
    ): void {
        if ($sourceModule === null || $sourceId === null || $sourceId <= 0) {
            return;
        }

        $singular = match ($sourceModule) {
            'companies'     => 'company_id',
            'contacts'      => 'contact_id',
            'partners'      => 'partner_id',
            'suppliers'     => 'supplier_id',
            'opportunities' => 'opportunity_id',
            'tickets'       => 'ticket_id',
            default         => rtrim($sourceModule, 's') . '_id',
        };

        $availableKeys = [];
        foreach ($fields as $k => $f) {
            if ($f instanceof FieldMetadata) {
                $availableKeys[$f->fieldKey] = true;
            } elseif (is_string($k)) {
                $availableKeys[$k] = true;
            }
        }

        foreach ([$singular, $sourceModule . '_id'] as $cKey) {
            if (isset($availableKeys[$cKey]) && !isset($initialRecord[$cKey])) {
                $initialRecord[$cKey] = (string) $sourceId;
                break;
            }
        }
    }

    /**
     * @param array<int, FieldMetadata>|array<string, mixed> $fields
     * @param array<string, mixed>                           $queryParams
     * @param array<string, mixed>                           $initialRecord
     * @param-out array<string, mixed>                       $initialRecord
     */
    public function populateQueryParamsIntoInitialRecord(
        array $fields,
        array $queryParams,
        array &$initialRecord,
    ): void {
        foreach ($fields as $field) {
            $fKey = $field instanceof FieldMetadata ? $field->fieldKey : (string) ($field['field_key'] ?? '');
            if ($fKey !== '' && isset($queryParams[$fKey]) && !isset($initialRecord[$fKey])
                && (string) $queryParams[$fKey] !== '') {
                $rawValue = (string) $queryParams[$fKey];
                $initialRecord[$fKey] = $this->isRichTextField($field)
                    ? HtmlSanitizerService::sanitizeRichText($rawValue)
                    : $rawValue;
            }
        }
    }

    private function isRichTextField(mixed $field): bool
    {
        if ($field instanceof FieldMetadata) {
            return in_array($field->uitypeName, ['editor_fullscreen', 'editor', 'rich_text'], true);
        }
        if (is_array($field)) {
            $uitypeId = (int) ($field['uitype_id'] ?? 0);
            $uitypeName = (string) ($field['uitype_name'] ?? $field['uitype'] ?? '');

            return $uitypeId === UiTypeId::EditorFullscreen->value
                || in_array($uitypeName, ['editor_fullscreen', 'editor', 'rich_text'], true);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $initialRecord
     * @param-out array<string, mixed> $initialRecord
     */
    public function resolveInitialCalendarDates(array &$initialRecord): void
    {
        if (empty($initialRecord['start_date'])) {
            $now = time();
            $rounded = (int) (ceil($now / 900) * 900);
            $initialRecord['start_date'] = date(self::DATETIME_FORMAT, $rounded);
            $initialRecord['end_date'] = date(self::DATETIME_FORMAT, $rounded + 3600);
            return;
        }

        if (empty($initialRecord['end_date'])) {
            $startTs = strtotime((string) $initialRecord['start_date']);
            if ($startTs !== false) {
                $initialRecord['end_date'] = date(self::DATETIME_FORMAT, $startTs + 3600);
            }
        }
    }
}
