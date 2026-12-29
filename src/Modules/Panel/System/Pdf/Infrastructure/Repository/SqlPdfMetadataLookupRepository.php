<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Infrastructure repository resolving `#10 system_fields` (`is_title = 1`), declarative
 * `config/pdf/defaults.php` rules, and `#60` PDF verification records without direct SQL in Application services.
 */
final class SqlPdfMetadataLookupRepository implements ResettableCacheInterface
{
    /** @var array<string, mixed>|null */
    private static ?array $defaultsCache = null;

    private readonly string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $trimmed = trim((string) ($tablePrefix ?? ''));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = preg_match('/^[a-z][a-z0-9]{0,6}_$/', $candidate) === 1 ? $candidate
            : AppTier::panel()->prefix();
    }

    public static function resetMemoryState(): void
    {
        self::$defaultsCache = null;
    }

    /**
     * Loads declarative PDF defaults from `config/pdf/defaults.php`.
     *
     * @return array<string, mixed>
     */
    public static function loadDefaults(): array
    {
        if (self::$defaultsCache !== null) {
            return self::$defaultsCache;
        }
        $file = dirname(__DIR__, 7) . '/config/pdf/defaults.php';
        $loaded = is_file($file) ? require $file : [];
        self::$defaultsCache = is_array($loaded) ? $loaded : [];

        return self::$defaultsCache;
    }

    /**
     * Resolves a list of string field keys from `config/pdf/defaults.php`.
     *
     * @return list<string>
     */
    public static function getDefaultFieldList(string $configKey): array
    {
        $defaults = self::loadDefaults();
        $raw = $defaults[$configKey] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $result = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = trim($entry);
            }
        }

        return $result;
    }

    /**
     * Queries `#10 system_fields` (`is_title = 1`) for the given module when a real DB schema is present.
     *
     * @return list<string>
     */
    public function findModuleTitleFields(string $moduleName): array
    {
        $cleanModule = strtolower(trim($moduleName));
        if ($cleanModule === '' || $this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }

        $prefixes = array_values(array_unique([$this->tablePrefix, AppTier::panel()->prefix()]));
        foreach ($prefixes as $prefix) {
            $fields = $this->queryTitleFieldsForPrefix($this->pdo, $prefix, $cleanModule);
            if ($fields !== []) {
                return $fields;
            }
        }

        return [];
    }

    /**
     * Persists a digital document verification checksum row into `{prefix}mod_pdf_verification_records`.
     */
    public function saveVerificationRecord(
        string $hash,
        int $templateId,
        string $moduleName,
        int $recordId,
        string $filename,
        string $checksum,
        int $userId
    ): void {
        if ($this->pdo === null || $recordId <= 0) {
            return;
        }

        try {
            $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_pdf_verification_records');
            $stmt = $this->pdo->prepare(
                'INSERT INTO ' . $quotedTable . ' ('
                . '`document_hash`, `template_id`, `module_name`, `record_id`, `filename`, '
                . '`checksum_sha256`, `created_by`'
                . ') VALUES (:hash, :tpl, :mod, :rec, :file, :chk, :uid) '
                . 'ON DUPLICATE KEY UPDATE `filename` = VALUES(`filename`), '
                . '`checksum_sha256` = VALUES(`checksum_sha256`)'
            );
            $stmt->execute([
                ':hash' => $hash,
                ':tpl'  => $templateId,
                ':mod'  => $moduleName,
                ':rec'  => $recordId,
                ':file' => $filename,
                ':chk'  => $checksum,
                ':uid'  => $userId,
            ]);
        } catch (PDOException $e) {
            error_log('[SqlPdfMetadataLookupRepository] saveVerificationRecord: ' . $e->getMessage());
        }
    }

    /** @return list<string> */
    private function queryTitleFieldsForPrefix(PDO $pdo, string $prefix, string $moduleName): array
    {
        $modTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_module_records');
        $fieldTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_field_records');
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        $fieldCols = SqlTableSchemaHelper::getTableColumns($pdo, $fieldTable);

        if (
            !isset($modCols['id'], $modCols['name'])
            || !isset($fieldCols['module_id'], $fieldCols['field_key'], $fieldCols['is_title'])
        ) {
            return [];
        }

        $orderSql = isset($fieldCols['sort_order']) ? 'ORDER BY f.`sort_order` ASC' : '';
        $keys = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT f.`field_key` FROM `{$fieldTable}` f "
                . "INNER JOIN `{$modTable}` m ON m.`id` = f.`module_id` "
                . "WHERE LOWER(m.`name`) = :mod AND f.`is_title` = 1 {$orderSql}"
            );
            $stmt->execute([':mod' => $moduleName]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $val) {
                if (is_string($val) && trim($val) !== '') {
                    $keys[] = trim($val);
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlPdfMetadataLookupRepository] queryTitleFieldsForPrefix: ' . $e->getMessage());
        }

        return array_values(array_unique($keys));
    }
}
