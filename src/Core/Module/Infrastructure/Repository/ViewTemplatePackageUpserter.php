<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persists declarative and imported ViewTemplate package records (`{prefix}core_view_template_records`),
 * adapting cleanly across MariaDB and SQLite schemas while preserving runtime `is_default` / `is_active` state.
 *
 * @package App\Core\Module\Infrastructure\Repository
 */
final readonly class ViewTemplatePackageUpserter
{
    private const string SQL_INSERT = 'INSERT INTO';
    private const string SQL_ID_COL = '`id`, ';
    private const string SQL_ID_PARAM = ':id, ';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::panel()->prefix();
    }

    /**
     * @param list<array<string, mixed>> $templates
     */
    public function upsertMany(
        string $packageCode,
        array $templates,
        int $userId = 1,
        string $version = '1.0.0',
    ): int {
        $rawTable = $this->tablePrefix . 'core_view_template_records';
        if ($templates === [] || !$this->tableExists($rawTable)) {
            return 0;
        }
        $colFlags = [
            'rich' => $this->columnExists($rawTable, 'wysiwyg_html'),
            'style' => $this->columnExists($rawTable, 'header_variant'),
            'shell' => $this->columnExists($rawTable, 'login_twig_template'),
            'timestamps' => $this->columnExists($rawTable, 'created_at')
                && $this->columnExists($rawTable, 'updated_at'),
        ];
        $count = 0;
        foreach ($templates as $tpl) {
            $code = trim((string) ($tpl['code'] ?? ''));
            if ($code !== '') {
                $this->executeUpsert($rawTable, $packageCode, $version, $tpl, $code, $userId, $colFlags);
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $tpl
     * @param array{rich: bool, style: bool, shell: bool, timestamps: bool} $colFlags
     */
    private function executeUpsert(
        string $rawTable,
        string $packageCode,
        string $version,
        array $tpl,
        string $code,
        int $userId,
        array $colFlags,
    ): void {
        $table = SqlIdentifierValidator::quote($rawTable);
        $verb = self::SQL_INSERT;
        $safeId = $this->resolveSafeTargetId($table, $code, $tpl['id'] ?? null);
        [$idCol, $idVal] = $safeId !== null ? [self::SQL_ID_COL, self::SQL_ID_PARAM] : ['', ''];
        [$styleCols, $styleVals, $styleParams] = $this->resolveOptionalStyleSql(
            $tpl,
            $colFlags['style'],
            $colFlags['shell']
        );
        [$richCols, $richVals, $richParams] = $this->resolveOptionalRichSql(
            $tpl,
            $colFlags['rich'],
            $colFlags['shell']
        );
        $update = $this->buildUpdateClause($colFlags);
        $sql = "{$verb} {$table} ({$idCol}`code`, `name`, `view_type`, `target_scope`, `layout_mode`, "
            . "`twig_template`, `style_config_json`, {$styleCols}{$richCols}`package_code`, `version`, `is_default`, "
            . "`is_active`, `created_by`, `owner`) VALUES ({$idVal}:code, :name, :vtype, :scope, :lmode, :twig, "
            . ":style, {$styleVals}{$richVals}:pkg, :ver, :def, :act, :uid1, :uid2){$update}";

        $params = [
            ':code' => $code,
            ':name' => (string) ($tpl['name'] ?? $code),
            ':vtype' => (string) ($tpl['view_type'] ?? 'single_article'),
            ':scope' => (string) ($tpl['target_scope'] ?? 'shop'),
            ':lmode' => (string) ($tpl['layout_mode'] ?? 'two_columns_8_4'),
            ':twig' => isset($tpl['twig_template']) ? (string) $tpl['twig_template'] : null,
            ':style' => $this->resolveStyleConfigJson($tpl),
            ':pkg' => $packageCode,
            ':ver' => (string) ($tpl['version'] ?? $version),
            ':def' => !empty($tpl['is_default']) ? 1 : 0,
            ':act' => !array_key_exists('is_active', $tpl) || !empty($tpl['is_active']) ? 1 : 0,
            ':uid1' => $userId,
            ':uid2' => $userId,
        ] + $styleParams + $richParams + ($safeId !== null ? [':id' => $safeId] : []);
        $this->pdo->prepare($sql)->execute($params);
    }

    private function resolveSafeTargetId(string $table, string $code, mixed $rawId): ?int
    {
        $byCode = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `code` = :lookup_code LIMIT 1");
        $byCode->execute([':lookup_code' => $code]);
        $existingId = $byCode->fetchColumn();
        if (is_numeric($existingId) && (int) $existingId > 0) {
            return (int) $existingId;
        }
        $desiredId = is_numeric($rawId) ? (int) $rawId : 0;
        if ($desiredId <= 0) {
            return null;
        }
        $byId = $this->pdo->prepare("SELECT 1 FROM {$table} WHERE `id` = :lookup_id LIMIT 1");
        $byId->execute([':lookup_id' => $desiredId]);

        return $byId->fetchColumn() === false ? $desiredId : null;
    }

    /**
     * @param array<string, mixed> $tpl
     * @return array{0: string, 1: string, 2: array<string, int|string|null>}
     */
    private function resolveOptionalStyleSql(array $tpl, bool $enabled, bool $hasShell): array
    {
        if (!$enabled) {
            return ['', '', []];
        }
        $cols = '`header_variant`, `container_width`, `color_primary`, `color_accent`, `font_family`, ';
        $vals = ':hvar, :cwid, :cpri, :cacc, :ffam, ';
        $params = [
            ':hvar' => $this->strOrDefault($tpl, 'header_variant', 'standard'),
            ':cwid' => $this->strOrDefault($tpl, 'container_width', 'container-xl'),
            ':cpri' => $this->strOrNull($tpl, 'color_primary'),
            ':cacc' => $this->strOrNull($tpl, 'color_accent'),
            ':ffam' => $this->strOrNull($tpl, 'font_family'),
        ];
        if ($hasShell) {
            [$sCols, $sVals, $sParams] = $this->resolveShellStyleSql($tpl);
            $cols .= $sCols;
            $vals .= $sVals;
            $params += $sParams;
        }

        return [$cols, $vals, $params];
    }

    /**
     * @param array<string, mixed> $tpl
     * @return array{0: string, 1: string, 2: array<string, int|string|null>}
     */
    private function resolveShellStyleSql(array $tpl): array
    {
        return [
            '`sticky_header`, `fluid_container`, `color_header_bg`, `color_body_bg`, `logo_url`, ',
            ':stkh, :flc, :chbg, :cbbg, :lurl, ',
            [
                ':stkh' => !array_key_exists('sticky_header', $tpl) || !empty($tpl['sticky_header']) ? 1 : 0,
                ':flc' => !empty($tpl['fluid_container']) ? 1 : 0,
                ':chbg' => $this->strOrNull($tpl, 'color_header_bg'),
                ':cbbg' => $this->strOrNull($tpl, 'color_body_bg'),
                ':lurl' => $this->strOrNull($tpl, 'logo_url'),
            ],
        ];
    }

    /** @param array<string, mixed> $tpl */
    private function strOrNull(array $tpl, string $key): ?string
    {
        return isset($tpl[$key]) ? (string) $tpl[$key] : null;
    }

    /** @param array<string, mixed> $tpl */
    private function strOrDefault(array $tpl, string $key, string $default): string
    {
        return isset($tpl[$key]) ? (string) $tpl[$key] : $default;
    }

    /**
     * @param array<string, mixed> $tpl
     * @return array{0: string, 1: string, 2: array<string, int|string|null>}
     */
    private function resolveOptionalRichSql(array $tpl, bool $enabled, bool $hasShell): array
    {
        if (!$enabled) {
            return ['', '', []];
        }
        $cols = '`widgets_enabled`, `wysiwyg_html`, `layout_json`, `description`, ';
        $vals = ':w_en, :html, :ljson, :descr, ';
        $params = [
            ':w_en' => !array_key_exists('widgets_enabled', $tpl) || !empty($tpl['widgets_enabled']) ? 1 : 0,
            ':html' => isset($tpl['wysiwyg_html']) ? (string) $tpl['wysiwyg_html'] : null,
            ':ljson' => isset($tpl['layout_json']) ? (string) $tpl['layout_json'] : null,
            ':descr' => isset($tpl['description']) ? (string) $tpl['description'] : null,
        ];
        if ($hasShell) {
            $cols .= '`login_twig_template`, `component_twig_template`, `error_twig_template`, `params_schema_json`, ';
            $vals .= ':ltwig, :ctwig, :etwig, :psjson, ';
            $params += [
                ':ltwig' => isset($tpl['login_twig_template']) ? (string) $tpl['login_twig_template'] : null,
                ':ctwig' => isset($tpl['component_twig_template']) ? (string) $tpl['component_twig_template'] : null,
                ':etwig' => isset($tpl['error_twig_template']) ? (string) $tpl['error_twig_template'] : null,
                ':psjson' => isset($tpl['params_schema_json']) ? (string) $tpl['params_schema_json'] : null,
            ];
        }

        return [$cols, $vals, $params];
    }

    /** @param array{rich: bool, style: bool, shell: bool, timestamps: bool} $colFlags */
    private function buildUpdateClause(array $colFlags): string
    {
        $isSqlite = $this->isSqlite();
        $preserveCustomized = $colFlags['timestamps'];
        $cols = ['name', 'view_type', 'target_scope', 'layout_mode', 'twig_template', 'style_config_json'];
        if ($colFlags['style']) {
            $cols = array_merge($cols, [
                'header_variant', 'container_width', 'color_primary', 'color_accent', 'font_family',
            ]);
        }
        if ($colFlags['rich']) {
            $cols = array_merge($cols, ['widgets_enabled', 'wysiwyg_html', 'layout_json', 'description']);
        }
        if ($colFlags['shell']) {
            $cols = array_merge($cols, [
                'sticky_header', 'fluid_container', 'color_header_bg', 'color_body_bg', 'logo_url',
                'login_twig_template', 'component_twig_template', 'error_twig_template',
            ]);
        }
        $structuralCols = $colFlags['shell']
            ? ['package_code', 'version', 'params_schema_json']
            : ['package_code', 'version'];
        $assignments = [];
        foreach ($cols as $col) {
            $incoming = $isSqlite ? "excluded.`{$col}`" : "VALUES(`{$col}`)";
            $assignments[] = $preserveCustomized
                ? "`{$col}` = CASE WHEN `updated_at` > `created_at` THEN `{$col}` ELSE {$incoming} END"
                : "`{$col}` = {$incoming}";
        }
        foreach ($structuralCols as $col) {
            $incoming = $isSqlite ? "excluded.`{$col}`" : "VALUES(`{$col}`)";
            $assignments[] = "`{$col}` = {$incoming}";
        }
        $prefix = $isSqlite ? ' ON CONFLICT(`code`) DO UPDATE SET ' : ' ON DUPLICATE KEY UPDATE ';

        return $prefix . implode(', ', $assignments);
    }

    /** @param array<string, mixed> $tpl */
    private function resolveStyleConfigJson(array $tpl): string
    {
        return isset($tpl['style_config']) && is_array($tpl['style_config'])
            ? (string) json_encode($tpl['style_config'], JSON_UNESCAPED_SLASHES)
            : (string) ($tpl['style_config_json'] ?? '{}');
    }

    private function tableExists(string $rawTable): bool
    {
        if (!SqlIdentifierValidator::isValid($rawTable)) {
            return false;
        }
        $sql = $this->isSqlite()
            ? "SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = :t"
            : 'SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => $rawTable]);

        return $stmt->fetchColumn() !== false;
    }

    private function columnExists(string $rawTable, string $column): bool
    {
        if ($this->isSqlite()) {
            $stmt = $this->pdo->query('PRAGMA table_info(' . SqlIdentifierValidator::quote($rawTable) . ')');
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return array_any($rows, static fn(array $r): bool => ($r['name'] ?? '') === $column);
        }
        $stmt = $this->pdo->prepare(
            'SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t AND `COLUMN_NAME` = :c LIMIT 1'
        );
        $stmt->execute([':t' => $rawTable, ':c' => $column]);

        return $stmt->fetchColumn() !== false;
    }

    private function isSqlite(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
