<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Repository\RecordLockPolicyRepositoryInterface;
use App\Core\Api\Infrastructure\Repository\SqlRecordLockPolicyRepository;
use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentModule;
use PDO;

/**
 * Loads and caches module field exemptions (`is_editable_when_locked`) and picklist option lock
 * policies (`locks_record_edit`, `is_lock_irreversible`, `required_transition_action`,
 * `unlock_action`, `lock_exempt_fields_json`) with bootstrap `picklist_defaults.php` fallbacks.
 *
 * @phpstan-type OptionLockPolicy array{
 *     locks_record_edit: bool,
 *     is_lock_irreversible: bool,
 *     required_transition_action: string|null,
 *     unlock_action: string|null,
 *     lock_exempt_fields: list<string>,
 *     fiscal_lock: bool
 * }
 * @phpstan-type ModuleLockMeta array{
 *     picklist_fields: array<string, array{picklist_id: int, picklist_name: string}>,
 *     editable_when_locked: array<string, bool>
 * }
 */
final class DeclarativeRecordLockPolicyLoader implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, ModuleLockMeta> */
    private static array $moduleMetaCache = [];

    /** @var array<string, array<string, OptionLockPolicy>> */
    private static array $optionPolicyCache = [];

    /** @var array<string, mixed>|null */
    private static ?array $bootstrapConfig = null;

    private readonly ?RecordLockPolicyRepositoryInterface $repository;
    private readonly int $sourceCacheId;
    private readonly string $tablePrefix;

    public function __construct(
        PDO|RecordLockPolicyRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $pdo instanceof PDO ? new SqlRecordLockPolicyRepository($pdo) : $pdo;
        $this->sourceCacheId = $pdo !== null ? spl_object_id($pdo) : 0;
        $candidate = trim((string) ($tablePrefix ?? ''));
        $resolved = $candidate !== ''
            ? rtrim($candidate, '_') . '_'
            : (new TierPrefixResolver(pdo: $rawPdo))->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
    }

    public static function resetMemoryState(): void
    {
        self::$moduleMetaCache = [];
        self::$optionPolicyCache = [];
        self::$bootstrapConfig = null;
    }

    /**
     * @param array<string, mixed>      $snapshot
     * @param array<string, mixed>      $changes
     * @param array<int, FieldMetadata> $fields
     * @return ModuleLockMeta
     */
    public function resolveModuleLockMeta(string $moduleName, array $snapshot, array $changes, array $fields): array
    {
        $meta = ['picklist_fields' => [], 'editable_when_locked' => []];
        if ($fields !== []) {
            foreach ($fields as $f) {
                if ($f->isEditableWhenLocked) {
                    $meta['editable_when_locked'][$f->fieldKey] = true;
                }
                if ($f->picklistId !== null && $f->picklistId > 0 && $f->fieldKey !== 'special_access') {
                    $meta['picklist_fields'][$f->fieldKey] = [
                        'picklist_id' => $f->picklistId,
                        'picklist_name' => self::resolveCanonicalPicklistName($moduleName, $f->fieldKey),
                    ];
                }
            }
        } elseif ($moduleName !== '') {
            $meta = $this->loadModuleLockMetaFromDb($moduleName);
        }

        $this->appendBootstrapFallbackPicklistFields($moduleName, $snapshot + $changes, $meta);

        return $meta;
    }

    /** @return OptionLockPolicy|null */
    public function findOptionPolicy(int $picklistId, string $picklistName, string $lowerValue): ?array
    {
        $policies = $this->loadPicklistPolicies($picklistId, $picklistName);

        return $policies[$lowerValue] ?? null;
    }

    public static function isBootstrapFiscalLockOption(string $picklistName, string $optionValue): bool
    {
        $valKey = strtolower(trim($optionValue));
        if ($valKey === '') {
            return false;
        }
        $policies = self::loadBootstrapPolicies($picklistName);

        return !empty($policies[$valKey]['fiscal_lock']);
    }

    /** @return ModuleLockMeta */
    private function loadModuleLockMetaFromDb(string $moduleName): array
    {
        if ($this->repository === null || !$this->repository->isRealDriver()) {
            return ['picklist_fields' => [], 'editable_when_locked' => []];
        }
        $cacheKey = $this->sourceCacheId . ':' . $this->tablePrefix . ':' . $moduleName;
        $cached = BoundedLruMap::get(self::$moduleMetaCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $meta = $this->repository->fetchModuleLockMeta($this->tablePrefix, $moduleName);
        BoundedLruMap::put(self::$moduleMetaCache, $cacheKey, $meta, self::MAX_CACHE_ENTRIES, self::class);

        return $meta;
    }

    /**
     * @param array<string, mixed> $data
     * @param ModuleLockMeta       $meta
     */
    private function appendBootstrapFallbackPicklistFields(string $moduleName, array $data, array &$meta): void
    {
        $cfg = self::loadBootstrapConfig();
        $picklists = is_array($cfg['picklists'] ?? null) ? $cfg['picklists'] : [];
        $aliases = is_array($cfg['picklist_aliases'] ?? null) ? $cfg['picklist_aliases'] : [];
        foreach (array_keys($data) as $rawCol) {
            $col = strtolower(trim((string) $rawCol));
            if ($col === '' || $col === 'special_access' || isset($meta['picklist_fields'][$col])) {
                continue;
            }
            $candidate = $col === 'status'
                ? rtrim($moduleName, 's') . '_status'
                : self::resolveCanonicalPicklistName($moduleName, $col);
            if (isset($picklists[$candidate]) || isset($aliases[$candidate])) {
                $meta['picklist_fields'][(string) $rawCol] = ['picklist_id' => 0, 'picklist_name' => $candidate];
            }
        }
    }

    /** @return array<string, OptionLockPolicy> */
    private function loadPicklistPolicies(int $picklistId, string $picklistName): array
    {
        if ($this->repository === null || $picklistId <= 0 || !$this->repository->isRealDriver()) {
            return self::loadBootstrapPolicies($picklistName);
        }
        $cacheKey = $this->sourceCacheId . ':' . $this->tablePrefix . ':pk:' . $picklistId;
        $cached = BoundedLruMap::get(self::$optionPolicyCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $rows = $this->repository->fetchPicklistPolicyRows($this->tablePrefix, $picklistId);
        $dbPkName = isset($rows[0]['picklist_name']) ? trim((string) $rows[0]['picklist_name']) : '';
        $defaults = self::loadBootstrapPolicies($dbPkName !== '' ? $dbPkName : $picklistName);
        foreach ($rows as $row) {
            $valKey = strtolower(trim((string) ($row['value'] ?? '')));
            if ($valKey !== '') {
                $defaults[$valKey] = self::hydrateDbPolicyRow($row, $defaults[$valKey] ?? null);
            }
        }
        BoundedLruMap::put(self::$optionPolicyCache, $cacheKey, $defaults, self::MAX_CACHE_ENTRIES, self::class);

        return $defaults;
    }

    private static function resolveCanonicalPicklistName(string $moduleName, string $fieldKey): string
    {
        $cleanKey = strtolower(trim($fieldKey));
        if ($cleanKey === 'document_status' && WarehouseDocumentModule::isQuantitativeDocument($moduleName)) {
            return 'warehouse_document_status';
        }

        return $cleanKey;
    }

    /**
     * @param array<string, mixed>  $row
     * @param OptionLockPolicy|null $base
     * @return OptionLockPolicy
     */
    private static function hydrateDbPolicyRow(array $row, ?array $base): array
    {
        $meta = [];
        if (isset($row['meta_json']) && is_string($row['meta_json'])) {
            $decoded = json_decode($row['meta_json'], true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        $parsedExempt = AbstractPicklistValueDto::parseLockExemptFields($row['lock_exempt_fields_json'] ?? null);

        return [
            'locks_record_edit' => !empty($row['locks_record_edit']),
            'is_lock_irreversible' => !empty($row['is_lock_irreversible']),
            'required_transition_action' => self::trimNull($row['required_transition_action'] ?? null),
            'unlock_action' => self::trimNull($row['unlock_action'] ?? null),
            'lock_exempt_fields' => $parsedExempt ?? ($base['lock_exempt_fields'] ?? []),
            'fiscal_lock' => (bool) ($meta['fiscal_lock'] ?? $base['fiscal_lock'] ?? false),
        ];
    }

    /** @return array<string, OptionLockPolicy> */
    private static function loadBootstrapPolicies(string $picklistName): array
    {
        $clean = strtolower(trim($picklistName));
        if ($clean === '') {
            return [];
        }
        $cfg = self::loadBootstrapConfig();
        $picklists = is_array($cfg['picklists'] ?? null) ? $cfg['picklists'] : [];
        $aliases = is_array($cfg['picklist_aliases'] ?? null) ? $cfg['picklist_aliases'] : [];
        $target = isset($aliases[$clean]) && is_string($aliases[$clean]) ? $aliases[$clean] : $clean;
        $rawList = is_array($picklists[$clean] ?? null) ? $picklists[$clean] : ($picklists[$target] ?? []);
        if (!is_array($rawList)) {
            return [];
        }
        $out = [];
        foreach ($rawList as $val => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $out[strtolower(trim((string) $val))] = [
                'locks_record_edit' => !empty($entry['locks_record_edit']),
                'is_lock_irreversible' => !empty($entry['is_lock_irreversible']),
                'required_transition_action' => self::trimNull($entry['required_transition_action'] ?? null),
                'unlock_action' => self::trimNull($entry['unlock_action'] ?? null),
                'lock_exempt_fields' => AbstractPicklistValueDto::parseLockExemptFields(
                    $entry['lock_exempt_fields'] ?? null
                ) ?? [],
                'fiscal_lock' => !empty($meta['fiscal_lock']),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapConfig(): array
    {
        if (self::$bootstrapConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/picklist_defaults.php';
            $loaded = is_file($file) ? require $file : [];
            self::$bootstrapConfig = is_array($loaded) ? $loaded : [];
        }

        return self::$bootstrapConfig;
    }

    private static function trimNull(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
