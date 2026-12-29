<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Service\PolymorphicRelationManager;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Synchronizes Webmail & `Emails (#67)` associations with unified `UIType 7008` columns
 * (`related_party_ref`, `contact_ref`, `process_ref`, `subprocess_ref`) and per-module
 * `{prefix}mod_emails_records_relations` storage.
 */
final readonly class EmailPolymorphicRelationBridge
{
    private const int EMAILS_MODULE_ID = 67;
    public const array RELATION_MODULE_MAP = [
        'company' => 'companies', 'companies' => 'companies', 'partner' => 'partners', 'partners' => 'partners',
        'supplier' => 'suppliers', 'suppliers' => 'suppliers', 'contact' => 'contacts', 'contacts' => 'contacts',
        'project' => 'projects', 'projects' => 'projects', 'process' => 'projects',
        'contract' => 'contracts', 'contracts' => 'contracts', 'campaign' => 'campaigns', 'campaigns' => 'campaigns',
        'opportunity' => 'opportunities', 'opportunities' => 'opportunities',
        'ticket' => 'tickets', 'tickets' => 'tickets', 'subprocess' => 'tickets',
        'task' => 'project_tasks', 'project_tasks' => 'project_tasks',
        'stage' => 'project_stages', 'project_stages' => 'project_stages',
        'quote' => 'quotes', 'quotes' => 'quotes', 'order' => 'orders', 'orders' => 'orders',
        'invoice' => 'invoices', 'invoices' => 'invoices',
    ];
    public const array MODULE_TO_SLOT_AND_UITYPE = [
        'companies' => ['related_party_ref', 'company'], 'partners' => ['related_party_ref', 'partner'],
        'suppliers' => ['related_party_ref', 'supplier'], 'contacts' => ['contact_ref', 'contact'],
        'projects' => ['process_ref', 'project'], 'contracts' => ['process_ref', 'contract'],
        'opportunities' => ['process_ref', 'opportunity'], 'campaigns' => ['process_ref', 'campaign'],
        'tickets' => ['subprocess_ref', 'ticket'], 'project_tasks' => ['subprocess_ref', 'task'],
        'project_stages' => ['subprocess_ref', 'stage'], 'quotes' => ['subprocess_ref', 'quote'],
        'orders' => ['subprocess_ref', 'order'], 'invoices' => ['subprocess_ref', 'invoice'],
    ];
    private const array CANONICAL_MODULE_IDS = [
        'contacts' => 38, 'companies' => 39, 'partners' => 40, 'tickets' => 50, 'contracts' => 51,
        'quotes' => 66, 'orders' => 69, 'invoices' => 70, 'projects' => 75, 'project_stages' => 76,
        'project_tasks' => 77, 'opportunities' => 86, 'suppliers' => 96, 'campaigns' => 105,
    ];
    private const array TITLE_CANDIDATES = [
        'name', 'company_name', 'partner_name', 'supplier_name', 'opportunity_name', 'contract_name',
        'project_name', 'stage_name', 'task_name', 'subject', 'order_number', 'quote_number', 'invoice_number',
    ];

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    public function isLiveDriver(): bool
    {
        $drv = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        return in_array($drv, ['mysql', 'sqlite'], true);
    }

    public function buildRefSelectFragment(string $table): string
    {
        if (!$this->isLiveDriver()) {
            return '';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $extra = '';
        foreach (['related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref'] as $refCol) {
            if (isset($cols[$refCol])) {
                $extra .= ", `{$refCol}`";
            }
        }

        return $extra;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function overlayRelationsTableRefs(int $emailRecordId, array $row): array
    {
        if (!$this->isLiveDriver() || !TierRegistry::isValidPrefix($this->tablePrefix)) {
            return $row;
        }
        $table = $this->tablePrefix . 'mod_emails_records';
        $mgr = new PolymorphicRelationManager($this->tablePrefix);
        $byRec = $mgr->batchFetchRelations(
            $this->pdo, self::EMAILS_MODULE_ID, [$emailRecordId], $this->tablePrefix, 'emails', $table
        );
        foreach ($byRec[$emailRecordId] ?? [] as $slotKey => $link) {
            if (!empty($row[$slotKey])) {
                continue;
            }
            $modName = $this->resolveModuleNameById($link['target_module_id']);
            if ($modName !== null && $link['target_record_id'] > 0) {
                $row[$slotKey] = $modName . ':' . $link['target_record_id'];
            }
        }

        return $row;
    }

    public function syncSlot(
        int $emailRecordId,
        string $slotKey,
        ?string $targetModule,
        ?int $targetRecordId,
        string $scopeSql,
        array $scopeParams,
    ): void {
        $validSlot = in_array($slotKey, ['related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref'], true);
        if (!$this->isLiveDriver() || $emailRecordId <= 0 || !$validSlot) {
            return;
        }
        $table = $this->tablePrefix . 'mod_emails_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $refVal = ($targetModule !== null && $targetModule !== '' && ($targetRecordId ?? 0) > 0)
            ? ($targetModule . ':' . $targetRecordId)
            : null;
        if (isset($cols[$slotKey])) {
            RecordCompanionTableResolver::updateScopedSlotColumn(
                $this->pdo, $table, $slotKey, $refVal, $emailRecordId, $scopeSql, $scopeParams
            );
        }
        if (!TierRegistry::isValidPrefix($this->tablePrefix)) {
            return;
        }
        $mgr = new PolymorphicRelationManager($this->tablePrefix);
        if ($refVal === null) {
            $mgr->removeRelation(
                $this->pdo, self::EMAILS_MODULE_ID, $emailRecordId, $slotKey, $this->tablePrefix, 'emails', $table
            );
        } else {
            $targetModId = $this->resolveModuleId((string) $targetModule);
            if ($targetModId > 0) {
                $mgr->saveRelation(
                    $this->pdo,
                    self::EMAILS_MODULE_ID,
                    $emailRecordId,
                    $slotKey,
                    $targetModId,
                    (int) $targetRecordId,
                    ['tier' => $this->tablePrefix, 'module_name' => 'emails', 'records_table' => $table]
                );
            }
        }
    }

    /** @param array<string, mixed> $crmContext */
    public function syncAllContextSlots(int $emailId, array $crmContext, string $scopeSql, array $scopeParams): void
    {
        if (!$this->isLiveDriver() || $emailId <= 0 || $crmContext === []) {
            return;
        }
        $partyMod = null;
        if (!empty($crmContext['company_id'])) {
            $partyMod = 'companies';
        } elseif (!empty($crmContext['partner_id'])) {
            $partyMod = 'partners';
        }
        $partyId = (int) ($crmContext['company_id'] ?? $crmContext['partner_id'] ?? 0);
        if ($partyMod !== null && $partyId > 0) {
            $this->syncSlot($emailId, 'related_party_ref', $partyMod, $partyId, $scopeSql, $scopeParams);
        }
        if (!empty($crmContext['contact_id'])) {
            $cid = (int) $crmContext['contact_id'];
            $this->syncSlot($emailId, 'contact_ref', 'contacts', $cid, $scopeSql, $scopeParams);
        }
        $proc = is_array($crmContext['process'] ?? null) ? $crmContext['process'] : [];
        $procMod = self::RELATION_MODULE_MAP[(string) ($proc['type'] ?? '')] ?? null;
        if ($procMod !== null && !empty($proc['id'])) {
            $this->syncSlot($emailId, 'process_ref', $procMod, (int) $proc['id'], $scopeSql, $scopeParams);
        }
        $sub = is_array($crmContext['subprocess'] ?? null) ? $crmContext['subprocess'] : [];
        $subMod = self::RELATION_MODULE_MAP[(string) ($sub['type'] ?? '')] ?? null;
        if ($subMod !== null && !empty($sub['id'])) {
            $this->syncSlot($emailId, 'subprocess_ref', $subMod, (int) $sub['id'], $scopeSql, $scopeParams);
        }
    }

    public function clearSlotsForRelationType(
        int $emailId,
        string $relationType,
        string $scopeSql,
        array $scopeParams,
    ): void {
        $slots = match ($relationType) {
            'company', 'partner', 'supplier', 'party' => ['related_party_ref'],
            'contact'                                 => ['contact_ref'],
            'process', 'project', 'contract', 'opportunity', 'campaign' => ['process_ref'],
            'subprocess', 'ticket', 'task', 'quote', 'order', 'invoice', 'stage' => ['subprocess_ref'],
            default => ['related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref'],
        };
        foreach ($slots as $slot) {
            $this->syncSlot($emailId, $slot, null, null, $scopeSql, $scopeParams);
        }
    }

    /** @return array<string, mixed>|null */
    public function fetchGenericTargetSummary(string $targetModule, int $recordId, string $uiType): ?array
    {
        $table = $this->tablePrefix . 'mod_' . $targetModule . '_records';
        $canQuery = $this->isLiveDriver()
            && $recordId > 0
            && SqlIdentifierValidator::isValid($targetModule)
            && SqlTableSchemaHelper::tableExists($this->pdo, $table);
        if (!$canQuery) {
            return null;
        }
        $row = (new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId, self::TITLE_CANDIDATES);
        if ($row === null || ((int) ($row['special_access'] ?? 1) !== 1)) {
            return null;
        }
        $title = '#' . $recordId;
        foreach (self::TITLE_CANDIDATES as $col) {
            $v = trim((string) ($row[$col] ?? ''));
            if ($v !== '') {
                $title = $v;
                break;
            }
        }

        return [
            'id' => $recordId, 'type' => $uiType, 'module' => $targetModule,
            'name' => $title, 'url' => '/' . str_replace('_', '-', $targetModule) . '/' . $recordId,
        ] + $row;
    }

    private function resolveModuleId(string $moduleName): int
    {
        $resolved = RecordCompanionTableResolver::resolveModuleIdByName($this->pdo, $this->tablePrefix, $moduleName);

        return ($resolved !== null && $resolved > 0) ? $resolved : (self::CANONICAL_MODULE_IDS[$moduleName] ?? 0);
    }

    private function resolveModuleNameById(int $moduleId): ?string
    {
        if ($moduleId <= 0) {
            return null;
        }
        $resolved = RecordCompanionTableResolver::resolveModuleNameById($this->pdo, $this->tablePrefix, $moduleId);
        if (is_string($resolved) && $resolved !== '') {
            return $resolved;
        }
        $flipped = array_flip(self::CANONICAL_MODULE_IDS);

        return $flipped[$moduleId] ?? null;
    }
}
