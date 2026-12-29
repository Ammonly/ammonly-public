<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Pure metadata/formatting and SQL query helper for `#34 system_prefixes`, loading `config/engine/prefixes.php`
 * defaults and formatting sequential document codes.
 */
final class NumberingPrefixCatalogHelper
{
    public const string DEFAULT_PATTERN = '{PREFIX}{NUMBER}';
    public const string TIER_WORKSPACE = 'workspace';
    public const string TIER_CRM = self::TIER_WORKSPACE;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $bootstrapDefaults = null;

    public static function resetCache(): void
    {
        self::$bootstrapDefaults = null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function loadBootstrapDefaults(): array
    {
        if (self::$bootstrapDefaults === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/prefixes.php';
            $loaded = is_file($file) ? require $file : [];
            self::$bootstrapDefaults = is_array($loaded) ? $loaded : [];
        }

        return self::$bootstrapDefaults;
    }

    /** @return list<string> */
    public static function collectDefaultPrefixes(string $moduleName): array
    {
        $defaults = self::loadBootstrapDefaults()[$moduleName] ?? null;
        $aliases = self::collectLegacyAliases($moduleName);

        return is_array($defaults)
            ? array_values(array_unique(array_filter([trim((string) ($defaults['prefix'] ?? '')), ...$aliases])))
            : [];
    }

    /** @return list<string> */
    public static function collectLegacyAliases(string $moduleName): array
    {
        $defaults = self::loadBootstrapDefaults()[$moduleName] ?? null;
        $aliases = is_array($defaults['aliases'] ?? null) ? $defaults['aliases'] : [];

        return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $aliases)))));
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function enrichWithResolvedTierModuleId(array $entry, string $pfx, string $moduleName = ''): array
    {
        $tier = self::tierFromPrefix($pfx);
        if ($moduleName !== '' && empty($entry['name'])) {
            $entry['name'] = $moduleName;
        }
        if (isset($entry['tier_module_ids'][$tier])) {
            $entry['module_id'] = (int) $entry['tier_module_ids'][$tier];
        }
        $suffix = (string) ($entry['table_suffix'] ?? 'mod_' . ($entry['entity_type'] ?? 'records'));
        $entry['table_name'] ??= $pfx . $suffix;

        return $entry;
    }

    /** @return array<string, mixed> */
    public static function buildFallbackEntry(string $clean): array
    {
        return [
            'name'              => $clean,
            'module_id'         => 0,
            'tier_module_ids'   => [],
            'label'             => ucfirst(str_replace('_', ' ', $clean)),
            'prefix'            => strtoupper(substr($clean, 0, 2) ?: 'RC'),
            'postfix'           => '',
            'aliases'           => [],
            'pattern'           => self::DEFAULT_PATTERN,
            'leading_zeros'     => 5,
            'field_key'         => 'id',
            'route_url'         => '/' . str_replace('_', '-', $clean),
            'table_suffix'      => 'mod_' . $clean . '_records',
            'entity_type'       => rtrim($clean, 's') ?: $clean,
            'title_field'       => 'name',
            'number_match_mode' => 'exact',
            'parent_fk_fields'  => [],
        ];
    }

    public static function formatCode(string $pfx, string $pat, int $zeros, int $num, string $post = ''): string
    {
        $seq = $zeros > 0 ? str_pad((string) $num, $zeros, '0', STR_PAD_LEFT) : (string) $num;

        return str_replace(
            ['{PREFIX}', '{POSTFIX}', '{NUMBER}', '{SEQ}', '{YYYY}'],
            [$pfx, $post, $seq, $seq, date('Y')],
            $pat !== '' ? $pat : self::DEFAULT_PATTERN
        );
    }

    /**
     * @param array{prefix: string, leading_zeros: int, pattern: string, current_number: int, postfix?: string} $seqData
     */
    public static function formatSequenceFromRow(array $seqData): string
    {
        $pfx = $seqData['prefix'];
        $post = (string) ($seqData['postfix'] ?? '');
        $zeros = max(0, $seqData['leading_zeros']);
        $pattern = trim($seqData['pattern']);
        $numStr = (string) $seqData['current_number'];
        $seq = $zeros > 0 ? str_pad($numStr, $zeros, '0', STR_PAD_LEFT) : $numStr;
        if ($pattern === '' && strlen($pfx) > 2) {
            return $pfx . '-' . date('Y') . '-' . $seq . $post;
        }
        $tpl = $pattern !== '' ? $pattern : self::DEFAULT_PATTERN;

        return str_replace(
            ['{PREFIX}', '{POSTFIX}', '{NUMBER}', '{SEQ}', '{YYYY}'],
            [$pfx, $post, $seq, $seq, date('Y')],
            $tpl
        );
    }

    public static function assertValidPrefix(string $prefix): string
    {
        if (!TierRegistry::isValidPrefix((string) ($prefix))) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of t1_, t2_, t3_.', $prefix)
            );
        }

        return $prefix;
    }

    public static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        if ($trimmed === '') {
            $resolved = (new TierPrefixResolver())->resolvePrefix();

            return self::assertValidPrefix($resolved);
        }

        return self::assertValidPrefix(rtrim($trimmed, '_') . '_');
    }

    public static function tierFromPrefix(string $prefix): string
    {
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($prefix);
        return $tier !== null ? $tier->value : self::TIER_WORKSPACE;
    }

    /** @return list<string> */
    public static function queryActivePrefixModuleNames(PDO $pdo, string $pfx): array
    {
        $safePfx = self::assertValidPrefix($pfx);
        $pfxTbl = $safePfx . 'core_prefix_records';
        $modTbl = $safePfx . 'core_module_records';
        $pCols = SqlTableSchemaHelper::getTableColumns($pdo, $pfxTbl);
        $mCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTbl);
        if (!isset($pCols['module_id'], $pCols['prefix'], $mCols['id'], $mCols['name'])) {
            return [];
        }
        $where = ['1 = 1'];
        if (isset($pCols['special_access'])) {
            $where[] = 'p.`special_access` = 1';
        }
        if (isset($pCols['is_active'])) {
            $where[] = 'p.`is_active` = 1';
        }
        if (isset($mCols['is_active'])) {
            $where[] = 'm.`is_active` = 1';
        }
        $quotedPfxTbl = SqlIdentifierValidator::quote($pfxTbl);
        $quotedModTbl = SqlIdentifierValidator::quote($modTbl);
        $sql = "SELECT DISTINCT LOWER(TRIM(m.`name`)) FROM {$quotedPfxTbl} p "
            . "INNER JOIN {$quotedModTbl} m ON m.`id` = p.`module_id` "
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY p.`id` ASC';
        try {
            $stmt = $pdo->query($sql);
            /** @var list<string> $rows */
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

            return array_values(array_filter($rows));
        } catch (PDOException $e) {
            error_log('[NumberingPrefixCatalogHelper::queryActivePrefixModuleNames] ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<string> */
    public static function queryActivePrefixStrings(PDO $pdo, string $pfx, int $moduleId): array
    {
        $safePfx = self::assertValidPrefix($pfx);

        return self::queryActivePrefixStringsFromTable($pdo, $safePfx . 'core_prefix_records', $moduleId);
    }

    /** @return list<string> */
    private static function queryActivePrefixStringsFromTable(PDO $pdo, string $table, int $moduleId): array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['module_id'], $cols['prefix'])) {
            return [];
        }
        $activeSql = (isset($cols['is_active']) ? ' AND `is_active` = 1' : '')
            . (isset($cols['special_access']) ? ' AND `special_access` = 1' : '');
        $patSel = isset($cols['pattern']) ? '`pattern`' : "'' AS `pattern`";
        try {
            $sql = "SELECT `prefix`, {$patSel} FROM {$quotedTable} WHERE `module_id` = :mid{$activeSql}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':mid' => $moduleId]);
            $tokens = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $tokens[] = trim((string) ($row['prefix'] ?? ''));
                $pat = trim((string) ($row['pattern'] ?? ''));
                if ($pat !== '' && preg_match('/^([A-Za-z]{1,10})[-_\/]?\{/', $pat, $m) === 1) {
                    $tokens[] = $m[1];
                }
            }

            return array_values(array_unique(array_filter($tokens)));
        } catch (PDOException $e) {
            error_log('[NumberingPrefixCatalogHelper::queryActivePrefixStrings] ' . $e->getMessage());

            return [];
        }
    }
}
