<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Mail\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Infrastructure\Provider\SqlSettingOptionsProvider;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Shared SQL repository resolving localized `#22 mail_templates` (`*_mod_mail_template_records`),
 * active `#21 mail_smtp` (`is_default = 1`), and `#17 system_languages` with `config/mail/` fallbacks.
 *
 * @phpstan-type ResolvedMailTemplate array{
 *     id: int,
 *     smtp_id: int|null,
 *     subject: string,
 *     body_html: string,
 *     body_text: string|null
 * }
 */
final class SqlSystemMailTemplateRepository implements ResettableCacheInterface
{
    private const string TEMPLATE_SUFFIX = 'mod_mail_template_records';
    private const string SMTP_SUFFIX = 'mod_mail_smtp_records';

    /** @var array<string, array<string, array{subject: string, body_html: string, body_text: string}>>|null */
    private static ?array $defaultCatalog = null;

    private readonly string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $trimmed = trim((string) ($tablePrefix ?? ''));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = preg_match('/^[a-z]+_$/', $candidate) === 1 ? $candidate : AppTier::panel()->prefix();
    }

    public static function resetMemoryState(): void
    {
        self::$defaultCatalog = null;
    }

    /**
     * Queries `{prefix}mod_mail_template_records` (and optional fallback tiers) for an active template row.
     *
     * @return ResolvedMailTemplate|null
     */
    public function findTemplate(
        string $code,
        string $locale = 'en',
        bool $includeFallbackTiers = false
    ): ?array {
        $cleanCode = trim($code);
        if ($this->pdo === null || $cleanCode === '') {
            return null;
        }
        $lang = $this->extractLangCode($locale, 'en');
        $tables = $this->buildCandidateTables($includeFallbackTiers);

        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return $this->probeMockPdoTables($this->pdo, $tables, $cleanCode, $lang);
        }

        $result = null;
        foreach ($tables as $table) {
            $found = $this->queryRealDriverTable($this->pdo, $table, $cleanCode, $lang);
            if ($found !== null) {
                $result = $found;
                break;
            }
        }

        return $result;
    }

    /**
     * Resolves a localized template from DB first, degrading cleanly to `config/mail/default_templates.php`.
     * Returns `null` when neither the database nor the default catalog defines `$code`.
     *
     * @return ResolvedMailTemplate|null
     */
    public function resolveTemplateWithDefaults(
        string $code,
        string $locale = 'en',
        bool $includeFallbackTiers = false
    ): ?array {
        $dbRow = $this->findTemplate($code, $locale, $includeFallbackTiers);
        if ($dbRow !== null) {
            return $dbRow;
        }

        return self::resolveFallbackTemplate($code, $locale);
    }

    /**
     * Resolves a template exclusively from `config/mail/default_templates.php`.
     * Never substitutes an unrelated template such as `SECURITY_ALERT` for unknown codes.
     *
     * @return ResolvedMailTemplate|null
     */
    public static function resolveFallbackTemplate(string $code, string $locale = 'en'): ?array
    {
        $cleanCode = trim($code);
        $catalog = self::loadDefaultTemplates();
        $variants = $cleanCode !== '' ? ($catalog[$cleanCode] ?? null) : null;
        if (!is_array($variants)) {
            error_log(sprintf('[SqlSystemMailTemplateRepository] Missing mail template code: %s', $cleanCode));

            return null;
        }
        $short = strtolower(substr(trim($locale), 0, 2));
        $lang = ($short !== '' && ctype_alpha($short)) ? $short : 'en';
        $picked = $variants[$lang] ?? $variants['en'] ?? reset($variants);

        if (!is_array($picked)) {
            error_log(sprintf('[SqlSystemMailTemplateRepository] Empty template variants for code: %s', $cleanCode));

            return null;
        }

        return [
            'id'        => 0,
            'smtp_id'   => null,
            'subject'   => (string) ($picked['subject'] ?? $cleanCode),
            'body_html' => (string) ($picked['body_html'] ?? ''),
            'body_text' => isset($picked['body_text']) ? (string) $picked['body_text'] : null,
        ];
    }

    /**
     * Resolves the active default SMTP server ID (`is_default = 1`, fallback first active) from `#21 mail_smtp`.
     */
    public function findDefaultSmtpId(bool $includePanelFallback = false): ?int
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }
        $prefixes = $includePanelFallback
            ? array_values(array_unique([$this->tablePrefix, AppTier::panel()->prefix()]))
            : [$this->tablePrefix];

        foreach ($prefixes as $pfx) {
            $id = $this->queryActiveSmtpId($this->pdo, $pfx . self::SMTP_SUFFIX);
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Indicates whether the physical `#21 mail_smtp` table exists in the connected database schema.
     */
    public function hasSmtpTable(bool $includePanelFallback = false): bool
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return false;
        }
        $prefixes = $includePanelFallback
            ? array_values(array_unique([$this->tablePrefix, AppTier::panel()->prefix()]))
            : [$this->tablePrefix];

        foreach ($prefixes as $pfx) {
            $safeTable = SqlIdentifierValidator::assertIdentifier($pfx . self::SMTP_SUFFIX);
            if (SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns active 2-letter ISO language codes from `#17 system_languages` (`*_core_language_records`).
     *
     * @return list<string>
     */
    public function getActiveLanguageCodes(): array
    {
        $options = (new SqlSettingOptionsProvider($this->pdo, $this->tablePrefix))->getLanguageOptions();
        $codes = [];
        foreach ($options as $opt) {
            $short = strtolower(substr(trim($opt['value']), 0, 2));
            if ($short !== '' && ctype_alpha($short) && !in_array($short, $codes, true)) {
                $codes[] = $short;
            }
        }

        return $codes !== [] ? $codes : ['pl', 'en'];
    }

    public function normalizeLocale(string $locale, string $fallback = 'pl'): string
    {
        $allowed = $this->getActiveLanguageCodes();
        $short = $this->extractLangCode($locale, $fallback);
        if (in_array($short, $allowed, true)) {
            return $short;
        }

        return in_array($fallback, $allowed, true) ? $fallback : ($allowed[0] ?? 'pl');
    }

    /**
     * @return array<string, array<string, array{subject: string, body_html: string, body_text: string}>>
     */
    public static function loadDefaultTemplates(): array
    {
        if (self::$defaultCatalog !== null) {
            return self::$defaultCatalog;
        }
        $file = dirname(__DIR__, 5) . '/config/mail/default_templates.php';
        $loaded = is_file($file) ? require $file : [];
        self::$defaultCatalog = is_array($loaded) ? $loaded : [];

        return self::$defaultCatalog;
    }

    /** @return list<string> */
    private function buildCandidateTables(bool $includeFallbackTiers): array
    {
        $primary = $this->tablePrefix . self::TEMPLATE_SUFFIX;
        if (!$includeFallbackTiers) {
            return [$primary];
        }

        return array_values(array_unique([
            $primary,
            AppTier::from('panel')->moduleTable('mail_template'),
            AppTier::from('crm')->moduleTable('mail_template'),
            AppTier::from('helpdesk')->moduleTable('mail_template'),
            AppTier::from('shop')->moduleTable('mail_template'),
        ]));
    }

    /**
     * @param list<string> $tables
     * @return ResolvedMailTemplate|null
     */
    private function probeMockPdoTables(PDO $pdo, array $tables, string $code, string $lang): ?array
    {
        foreach ($tables as $table) {
            $safeTable = SqlIdentifierValidator::assertIdentifier($table);
            try {
                $stmt = $pdo->prepare(
                    "SELECT `subject`, `body_html`, `body_text` FROM `{$safeTable}` WHERE `code` = :code "
                    . "AND `language_code` = :locale AND `status` = 'active' AND `special_access` = 1 LIMIT 1"
                );
                if ($stmt !== false) {
                    $stmt->execute([':code' => $code, ':locale' => $lang]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (is_array($row)) {
                        return $this->hydrateTemplateRow($row);
                    }
                }
                $fb = $pdo->prepare(
                    "SELECT `subject`, `body_html`, `body_text` FROM `{$safeTable}` WHERE `code` = :code "
                    . "AND `status` = 'active' AND `special_access` = 1 ORDER BY (`language_code` = 'en') DESC LIMIT 1"
                );
                if ($fb !== false) {
                    $fb->execute([':code' => $code]);
                    $fbRow = $fb->fetch(PDO::FETCH_ASSOC);
                    if (is_array($fbRow)) {
                        return $this->hydrateTemplateRow($fbRow);
                    }
                }
            } catch (Exception $e) {
                error_log('[SqlSystemMailTemplateRepository] mock probe skipped: ' . $e->getMessage());
            }
        }

        return null;
    }

    /** @return ResolvedMailTemplate|null */
    private function queryRealDriverTable(PDO $pdo, string $table, string $code, string $lang): ?array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['code'], $cols['subject'], $cols['body_html'])) {
            return null;
        }
        $selectCols = array_values(array_intersect(
            ['id', 'smtp_id', 'subject', 'body_html', 'body_text'],
            array_keys($cols)
        ));
        $selectSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $selectCols));
        $where = ['`code` = :code'];
        if (isset($cols['status'])) {
            $where[] = "`status` = 'active'";
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        $baseWhere = implode(' AND ', $where);

        $result = null;
        try {
            if (isset($cols['language_code'])) {
                $stmt = $pdo->prepare(
                    "SELECT {$selectSql} FROM `{$safeTable}` WHERE {$baseWhere} AND `language_code` = :lang LIMIT 1"
                );
                $stmt->execute([':code' => $code, ':lang' => $lang]);
                $exact = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($exact)) {
                    $result = $this->hydrateTemplateRow($exact);
                }
            }
            if ($result === null) {
                $orderSql = isset($cols['id']) ? ' ORDER BY `id` ASC' : '';
                $fbStmt = $pdo->prepare(
                    "SELECT {$selectSql} FROM `{$safeTable}` WHERE {$baseWhere}{$orderSql} LIMIT 1"
                );
                $fbStmt->execute([':code' => $code]);
                $fb = $fbStmt->fetch(PDO::FETCH_ASSOC);
                $result = is_array($fb) ? $this->hydrateTemplateRow($fb) : null;
            }
        } catch (Exception $e) {
            error_log('[SqlSystemMailTemplateRepository] queryRealDriverTable: ' . $e->getMessage());
        }

        return $result;
    }

    private function queryActiveSmtpId(PDO $pdo, string $table): ?int
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['id'])) {
            return null;
        }
        $where = [];
        if (isset($cols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($cols['status'])) {
            $where[] = "`status` = 'active'";
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $orderSql = isset($cols['is_default']) ? 'ORDER BY `is_default` DESC, `id` ASC' : 'ORDER BY `id` ASC';

        try {
            $stmt = $pdo->query("SELECT `id` FROM `{$safeTable}` {$whereSql} {$orderSql} LIMIT 1");
            $val = $stmt !== false ? $stmt->fetchColumn() : false;

            return ($val !== false && (int) $val > 0) ? (int) $val : null;
        } catch (Exception $e) {
            error_log('[SqlSystemMailTemplateRepository] queryActiveSmtpId: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return ResolvedMailTemplate
     */
    private function hydrateTemplateRow(array $row): array
    {
        return [
            'id'        => isset($row['id']) ? (int) $row['id'] : 0,
            'smtp_id'   => (!empty($row['smtp_id']) && (int) $row['smtp_id'] > 0) ? (int) $row['smtp_id'] : null,
            'subject'   => (string) ($row['subject'] ?? ''),
            'body_html' => (string) ($row['body_html'] ?? ''),
            'body_text' => isset($row['body_text']) ? (string) $row['body_text'] : null,
        ];
    }

    private function extractLangCode(string $locale, string $fallback): string
    {
        $short = strtolower(substr(trim($locale), 0, 2));

        return ($short !== '' && ctype_alpha($short)) ? $short : $fallback;
    }
}
