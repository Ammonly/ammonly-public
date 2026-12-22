<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Model\SystemPatchRecordDto;
use App\Core\Updater\Domain\Repository\SystemPatchRepositoryInterface;
use App\Core\Updater\Security\ZipSecurityGuard;
use PDO;
use PDOException;
use WeakMap;

/**
 * PDO-backed repository persisting manual hotfix entries in `{prefix}core_system_patches`.
 */
final class SqlSystemPatchRepository implements SystemPatchRepositoryInterface, ResettableCacheInterface
{
    private const string TABLE_SUFFIX = 'core_system_patches';
    private const string STATUS_ACTIVE = 'active';
    private const string STATUS_WARNING = 'health_warning';
    private const string STATUS_SUPERSEDED = 'superseded';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_STATUS = 'status';

    /** @var list<string> */
    private const array ALL_COLUMNS = [
        'id', 'patch_id', 'title', 'source_type', 'source_reference',
        'package_size_bytes', 'package_checksum', 'signing_key_id', 'applied_on_version',
        'status', 'superseded_by_version', 'profile',
        'files_updated', 'files_deleted', 'schema_changes', 'duration_ms',
        'touched_files_json', 'backup_reference', 'actor_id', 'applied_by',
        'execution_log_json', 'installed_at', 'special_access',
    ];

    /** @var WeakMap<PDO, array<string, list<string>>>|null */
    private static ?WeakMap $columnCache = null;

    private readonly string $prefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::panel()->prefix();
    }

    public static function resetMemoryState(): void
    {
        self::$columnCache = null;
    }

    public function countActivePatches(): int
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return 0;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $where = 'WHERE `status` IN (:st1, :st2)'
            . (in_array(self::COL_SPECIAL_ACCESS, $cols, true) ? ' AND `special_access` = 1' : '');

        try {
            $stmt = $this->pdo->prepare("SELECT COUNT(`id`) FROM {$quoted} {$where}");
            $stmt->execute([':st1' => self::STATUS_ACTIVE, ':st2' => self::STATUS_WARNING]);

            return max(0, (int) $stmt->fetchColumn());
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] countActivePatches failed: ' . $e->getMessage());

            return 0;
        }
    }

    public function findById(int $id): ?SystemPatchRecordDto
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($id <= 0 || $table === null || $cols === []) {
            return null;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $select = $this->formatColumnSelectList($cols);
        $where = in_array(self::COL_SPECIAL_ACCESS, $cols, true)
            ? 'WHERE `id` = :id AND `special_access` = 1'
            : 'WHERE `id` = :id';

        try {
            $stmt = $this->pdo->prepare("SELECT {$select} FROM {$quoted} {$where} LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? SystemPatchRecordDto::fromRow($row) : null;
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] findById failed: ' . $e->getMessage());

            return null;
        }
    }

    public function listPatches(int $page = 1, int $perPage = 25): array
    {
        $safePage = max(1, $page);
        $safePerPage = min(100, max(1, $perPage));
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $where = in_array(self::COL_SPECIAL_ACCESS, $cols, true) ? 'WHERE `special_access` = 1' : '';
        $offset = ($safePage - 1) * $safePerPage;
        $select = $this->formatColumnSelectList($cols);

        try {
            $cntStmt = $this->pdo->query("SELECT COUNT(`id`) FROM {$quoted} {$where}");
            $total = $cntStmt !== false ? (int) $cntStmt->fetchColumn() : 0;

            $sql = "SELECT {$select} FROM {$quoted} {$where} ORDER BY `id` DESC LIMIT :lim OFFSET :off";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':lim', $safePerPage, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
            $stmt->execute();

            $items = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $items[] = SystemPatchRecordDto::fromRow($row);
                }
            }

            return ['items' => $items, 'total' => $total, 'page' => $safePage, 'per_page' => $safePerPage];
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] listPatches failed: ' . $e->getMessage());

            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }
    }

    public function recordPatch(array $entry): int
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return 0;
        }

        $insertCols = [];
        $placeholders = [];
        $params = [];
        foreach ($this->buildInsertCandidateMap($this->prefix, $entry) as $colName => $value) {
            if (in_array($colName, $cols, true)) {
                $insertCols[] = '`' . $colName . '`';
                $placeholders[] = ':p_' . $colName;
                $params[':p_' . $colName] = $value;
            }
        }
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            SqlIdentifierValidator::quote($table), implode(', ', $insertCols), implode(', ', $placeholders)
        );
        try {
            $this->pdo->prepare($sql)->execute($params);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] recordPatch failed: ' . $e->getMessage());
            return 0;
        }
    }

    public function updatePatchStatus(int $id, string $status, ?string $supersededByVersion = null): bool
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($id <= 0 || $table === null || !in_array(self::COL_STATUS, $cols, true)) {
            return false;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $hasSupCol = in_array('superseded_by_version', $cols, true);
        $setClause = 'SET `status` = :st' . ($hasSupCol ? ', `superseded_by_version` = :sup' : '');
        $params = $hasSupCol
            ? [':st' => $status, ':sup' => $supersededByVersion, ':id' => $id]
            : [':st' => $status, ':id' => $id];

        try {
            $stmt = $this->pdo->prepare("UPDATE {$quoted} {$setClause} WHERE `id` = :id");
            $stmt->execute($params);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] updatePatchStatus failed: ' . $e->getMessage());
            return false;
        }
    }

    public function markSupersededByRelease(string $releaseVersion, array $releaseTouchedFiles): int
    {
        $cleanVersion = trim($releaseVersion);
        if ($cleanVersion === '') {
            return 0;
        }

        /** @var array<string, bool> $coveredSet */
        $coveredSet = [];
        foreach ($releaseTouchedFiles as $path) {
            $norm = ltrim(str_replace('\\', '/', trim($path)), '/');
            if ($norm !== '') {
                $coveredSet[$norm] = true;
            }
        }

        $supersededCount = 0;
        foreach ($this->listPatches(1, 100)['items'] as $item) {
            if (
                in_array($item->status, [self::STATUS_ACTIVE, self::STATUS_WARNING], true)
                && $this->isPatchCoveredByRelease($item->touchedFiles, $coveredSet)
                && $this->updatePatchStatus($item->id, self::STATUS_SUPERSEDED, $cleanVersion)
            ) {
                $supersededCount++;
            }
        }

        return $supersededCount;
    }

    /** @return list<string> */
    public function resolveAllowedRemoteHosts(): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_value` FROM `{$panelPrefix}core_settings_records` "
                . 'WHERE `setting_key` = :k AND `special_access` = 1 LIMIT 1'
            );
            $stmt->execute([':k' => 'updater_allowed_patch_hosts']);
            $raw = $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] resolveAllowedRemoteHosts notice: ' . $e->getMessage());

            return [];
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn(string $h): bool => $h !== ''));
    }

    /**
     * @param list<string> $patchFiles
     * @param array<string, bool> $coveredSet
     */
    private function isPatchCoveredByRelease(array $patchFiles, array $coveredSet): bool
    {
        if ($patchFiles === []) {
            return false;
        }
        $hasTransitionGuard = (new \ReflectionClass(ZipSecurityGuard::class))
            ->hasMethod('isEphemeralHotfixTransitionPath');
        foreach ($patchFiles as $file) {
            $norm = ltrim(str_replace('\\', '/', trim($file)), '/');
            $isEphemeral = $hasTransitionGuard
                ? ZipSecurityGuard::isEphemeralHotfixTransitionPath($norm)
                : str_starts_with(strtolower($norm), 'extensions/release/transitions/');
            if ($norm === '' || $isEphemeral) {
                continue;
            }
            if (!isset($coveredSet[$norm])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function buildInsertCandidateMap(string $targetPrefix, array $entry): array
    {
        $defaultProfile = match ($targetPrefix) {
            AppTier::helpdesk()->prefix() => 'helpdesk',
            AppTier::crm()->prefix() => 'crm',
            AppTier::shop()->prefix() => 'shop',
            default => 'panel',
        };
        $touched = $entry['touched_files'] ?? ($entry['touched_files_json'] ?? []);
        $touchedJson = $this->encodeJsonField(is_array($touched) ? array_values($touched) : $touched) ?? '[]';
        $logJson = $this->encodeJsonField($entry['execution_log'] ?? ($entry['execution_log_json'] ?? null));

        return [
            'patch_id'              => trim((string) ($entry['patch_id'] ?? 'hotfix')),
            'title'                 => trim((string) ($entry['title'] ?? '')),
            'source_type'           => (string) ($entry['source_type'] ?? 'manual_zip'),
            'source_reference'      => $entry['source_reference'] ?? null,
            'package_size_bytes'    => $entry['package_size_bytes'] ?? null,
            'package_checksum'      => $entry['package_checksum'] ?? null,
            'signing_key_id'        => $entry['signing_key_id'] ?? null,
            'applied_on_version'    => $entry['applied_on_version'] ?? null,
            self::COL_STATUS        => (string) ($entry['status'] ?? self::STATUS_ACTIVE),
            'superseded_by_version' => $entry['superseded_by_version'] ?? null,
            'profile'               => (string) ($entry['profile'] ?? $defaultProfile),
            'files_updated'         => max(0, (int) ($entry['files_updated'] ?? 0)),
            'files_deleted'         => max(0, (int) ($entry['files_deleted'] ?? 0)),
            'schema_changes'        => max(0, (int) ($entry['schema_changes'] ?? 0)),
            'duration_ms'           => max(0, (int) ($entry['duration_ms'] ?? 0)),
            'touched_files_json'    => $touchedJson,
            'backup_reference'      => $entry['backup_reference'] ?? null,
            'actor_id'              => $entry['actor_id'] ?? null,
            'applied_by'            => (string) ($entry['applied_by'] ?? 'system:hotfix'),
            'execution_log_json'    => $logJson,
            'installed_at'          => (string) ($entry['installed_at'] ?? date('Y-m-d H:i:s')),
            self::COL_SPECIAL_ACCESS => (int) ($entry['special_access'] ?? 1),
        ];
    }

    /** @return list<string> */
    private function discoverAvailableColumns(string $table): array
    {
        $map = self::$columnCache ??= new WeakMap();
        $perPdo = $map[$this->pdo] ?? [];
        if (isset($perPdo[$table])) {
            return $perPdo[$table];
        }

        $found = [];
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $driver === 'sqlite'
                ? $this->pdo->query("PRAGMA table_info({$quoted})")
                : $this->pdo->query("SHOW COLUMNS FROM {$quoted}");
            if ($stmt !== false) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = (string) ($row['name'] ?? ($row['Field'] ?? ''));
                    if ($name !== '' && in_array($name, self::ALL_COLUMNS, true)) {
                        $found[] = $name;
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlSystemPatchRepository] Column discovery notice: ' . $e->getMessage());

            return [];
        }

        if ($found !== []) {
            RuntimeMemoryRegistry::register(self::class);
            $perPdo[$table] = $found;
            $map[$this->pdo] = $perPdo;
        }

        return $found;
    }

    private function resolveSafeTable(string $targetPrefix): ?string
    {
        $table = $targetPrefix . self::TABLE_SUFFIX;

        return SqlIdentifierValidator::isValid($table) ? $table : null;
    }

    /** @param list<string> $cols */
    private function formatColumnSelectList(array $cols): string
    {
        return implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
    }

    private function encodeJsonField(mixed $value): ?string
    {
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
