<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Record Creation Prefill Resolver.
 *
 * Resolves initial record payload during creation, duplication, and cascading polymorphic relationship prefills.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class RecordCreationPrefillResolver
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * RecordCreationPrefillResolver constructor.
     *
     * @param CentralEngineApiController $engineApi Central Engine API Controller instance.
     */
    public function __construct(
        private CentralEngineApiController $engineApi,
    ) {
    }

    /**
     * Resolves initial record payload when duplicating from an existing record.
     *
     * @param string            $moduleName      Module machine name.
     * @param int|null          $duplicateFromId Source record ID.
     * @param PermissionContext $context         Security context.
     * @return array<string, mixed> Initialized record fields.
     */
    public function resolveDuplicateInitialRecord(
        string            $moduleName,
        ?int              $duplicateFromId,
        PermissionContext $context,
    ): array {
        if ($duplicateFromId === null || $duplicateFromId <= 0) {
            return [];
        }

        try {
            $source = $this->engineApi->fetchRecord($moduleName, $duplicateFromId, $context);
            unset(
                $source['id'],
                $source['created_at'],
                $source['updated_at'],
                $source['created_by']
            );

            if (isset($source['code']) && is_string($source['code'])) {
                $source['code'] .= '_copy';
            }
            if (isset($source['name']) && is_string($source['name'])) {
                $source['name'] = $this->formatDuplicatedName($source['name']);
            }
            if (isset($source['label']) && is_string($source['label'])) {
                $source['label'] = $this->formatDuplicatedName($source['label']);
            }
            if (isset($source['is_system'])) {
                $source['is_system'] = 0;
            }
            if (isset($source['is_protected'])) {
                $source['is_protected'] = 0;
            }
            $source['owner'] = $context->actorUserId;

            return $source;
        } catch (\Exception $e) {
            error_log('[RecordCreationPrefillResolver] Failed duplicate initial record: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Formats duplicated record name or label by appending copy suffix.
     *
     * @param string $name Original name or label.
     * @return string Cloned name.
     */
    private function formatDuplicatedName(string $name): string
    {
        if (preg_match('/^[a-z0-9_]+$/', $name)) {
            return $name . '_copy';
        }
        return $name . ' (Copy)';
    }

    /**
     * Resolves cascading polymorphic relation references and labels for calendar and work time.
     *
     * @param string               $moduleName    Target module name.
     * @param string|null          $sourceModule  Source module name if provided.
     * @param int|null             $sourceId      Source record ID if provided.
     * @param array<string, mixed> $initialRecord Preloaded record data map (by ref).
     * @param array<string, mixed> $queryParams   Request query parameters.
     * @param PermissionContext    $context       Security context.
     */
    public function resolvePolymorphicPrefills(
        string            $moduleName,
        ?string           $sourceModule,
        ?int              $sourceId,
        array             &$initialRecord,
        array             $queryParams,
        PermissionContext $context,
    ): void {
        if (!\App\Core\Engine\Domain\Model\ModuleMetadata::matchesBootstrapCapability(
            $moduleName,
            'polymorphic_prefill'
        )) {
            return;
        }

        $effMod = $sourceModule;
        $effId = $sourceId ?? 0;
        if ($effMod === null || $effId <= 0) {
            foreach (['subprocess_ref', 'process_ref', 'related_party_ref'] as $refKey) {
                $refVal = (string) ($initialRecord[$refKey] ?? $queryParams[$refKey] ?? '');
                if ($refVal !== '' && str_contains($refVal, ':')) {
                    [$rMod, $rIdStr] = explode(':', $refVal, 2);
                    $effMod = $rMod;
                    $effId = (int) $rIdStr;
                    break;
                }
            }
        }

        if ($effMod === null || $effId <= 0) {
            return;
        }

        try {
            match ($effMod) {
                'project_tasks'                     => $this->cascadeTaskPrefill($effId, $initialRecord, $context),
                'tickets'                           => $this->cascadeTicketPrefill($effId, $initialRecord, $context),
                'projects', 'contracts'             => $this->cascadeProjectOrContractPrefill(
                    $effMod,
                    $effId,
                    $initialRecord,
                    $context
                ),
                'companies', 'partners', 'contacts' => $this->cascadePartyPrefill(
                    $effMod,
                    $effId,
                    $initialRecord,
                    $context
                ),
                default                             => null,
            };
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Cascades Task upwards: Task -> Project -> Company.
     *
     * @param int                  $taskId        Task record ID.
     * @param array<string, mixed> $initialRecord Record payload to populate.
     * @param PermissionContext    $context       Security context.
     */
    public function cascadeTaskPrefill(int $taskId, array &$initialRecord, PermissionContext $context): void
    {
        $task = $this->engineApi->fetchRecord('project_tasks', $taskId, $context);
        $initialRecord['subprocess_ref'] = 'project_tasks:' . $taskId;
        $initialRecord['subprocess_ref_label'] = (string) ($task['task_name'] ?? ('#' . $taskId));

        $projectId = (int) ($task['project_id'] ?? 0);
        if ($projectId > 0) {
            $this->cascadeProjectOrContractPrefill('projects', $projectId, $initialRecord, $context);
        }
    }

    /**
     * Cascades Ticket upwards: Ticket -> Company / Contact.
     *
     * @param int                  $ticketId      Ticket record ID.
     * @param array<string, mixed> $initialRecord Record payload to populate.
     * @param PermissionContext    $context       Security context.
     */
    public function cascadeTicketPrefill(int $ticketId, array &$initialRecord, PermissionContext $context): void
    {
        $ticket = $this->engineApi->fetchRecord('tickets', $ticketId, $context);
        $initialRecord['subprocess_ref'] = 'tickets:' . $ticketId;
        $label = (string) ($ticket['subject'] ?? $ticket['ticket_subject'] ?? ('#' . $ticketId));
        $initialRecord['subprocess_ref_label'] = $label;

        $companyId = (int) ($ticket['company_id'] ?? 0);
        $contactId = (int) ($ticket['contact_id'] ?? 0);
        if ($companyId > 0) {
            $this->cascadePartyPrefill('companies', $companyId, $initialRecord, $context);
        } elseif ($contactId > 0) {
            $this->cascadePartyPrefill('contacts', $contactId, $initialRecord, $context);
        }
    }

    /**
     * Cascades Project or Contract upwards to Company.
     *
     * @param string               $procMod       Process module (projects/contracts).
     * @param int                  $procId        Process record ID.
     * @param array<string, mixed> $initialRecord Record payload to populate.
     * @param PermissionContext    $context       Security context.
     */
    public function cascadeProjectOrContractPrefill(
        string            $procMod,
        int               $procId,
        array             &$initialRecord,
        PermissionContext $context,
    ): void {
        $record = $this->engineApi->fetchRecord($procMod, $procId, $context);
        $nameKey = $procMod === 'projects' ? 'project_name' : 'contract_name';
        $initialRecord['process_ref'] = $procMod . ':' . $procId;
        $initialRecord['process_ref_label'] = (string) ($record[$nameKey] ?? ('#' . $procId));

        $companyId = (int) ($record['company_id'] ?? 0);
        if ($companyId > 0) {
            $this->cascadePartyPrefill('companies', $companyId, $initialRecord, $context);
        }
    }

    /**
     * Cascades Company / Partner / Contact reference and label.
     *
     * @param string               $partyMod      Party module.
     * @param int                  $partyId       Party record ID.
     * @param array<string, mixed> $initialRecord Record payload to populate.
     * @param PermissionContext    $context       Security context.
     */
    public function cascadePartyPrefill(
        string            $partyMod,
        int               $partyId,
        array             &$initialRecord,
        PermissionContext $context,
    ): void {
        $party = $this->engineApi->fetchRecord($partyMod, $partyId, $context);
        $initialRecord['related_party_ref'] = $partyMod . ':' . $partyId;

        $label = match ($partyMod) {
            'companies' => (string) ($party['name'] ?? $party['company_name'] ?? ''),
            'partners'  => (string) ($party['name'] ?? $party['partner_name'] ?? ''),
            'contacts'  => trim(($party['first_name'] ?? '') . ' ' . ($party['last_name'] ?? '')),
            default     => (string) ($party['name'] ?? $party['subject'] ?? ''),
        };
        $initialRecord['related_party_ref_label'] = $label !== '' ? $label : ('#' . $partyId);
    }

    /**
     * Populates initial source relation foreign keys if matching fields exist.
     *
     * @param string|null                                    $sourceModule  Source module.
     * @param int|null                                       $sourceId      Source record ID.
     * @param array<int, FieldMetadata>|array<string, mixed> $fields        Module fields metadata.
     * @param array<string, mixed>                           $initialRecord Initial record payload.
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
            'companies' => 'company_id',
            'contacts'  => 'contact_id',
            'partners'  => 'partner_id',
            'tickets'   => 'ticket_id',
            default     => rtrim($sourceModule, 's') . '_id',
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
     * Copies non-empty query parameters into initial record fields.
     *
     * @param array<int, FieldMetadata>|array<string, mixed> $fields        Module fields metadata.
     * @param array<string, mixed>                           $queryParams   Query parameters from request.
     * @param array<string, mixed>                           $initialRecord Initial record payload.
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

            return in_array($uitypeId, [1017, 1018, 1019], true)
                || in_array($uitypeName, ['editor_fullscreen', 'editor', 'rich_text'], true);
        }

        return false;
    }

    /**
     * Prepopulates rounded default start/end dates for the calendar module.
     *
     * @param array<string, mixed> $initialRecord Initial record payload.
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
