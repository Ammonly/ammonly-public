<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Persists cloned Storefront child-theme records into `s_core_view_template_records`
 * inside an atomic database transaction.
 *
 * @package App\Core\Template\Infrastructure\Repository
 */
final readonly class ClonedStorefrontThemeDatabasePersister
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * Finds the source Storefront theme row by ID (or active default when ID is omitted).
     *
     * @return array<string, mixed>|null
     */
    public function findSourceStorefrontTheme(?int $sourceTemplateId = null): ?array
    {
        $table = SqlIdentifierValidator::quote(AppTier::from('shop')->prefix() . 'core_view_template_records');
        $cols = '`id`, `code`, `name`, `package_code`, `layout_mode`, `header_variant`, `container_width`, '
            . '`sticky_header`, `fluid_container`, `color_primary`, `color_accent`, `font_family`, '
            . '`twig_template`, `style_config_json`';

        if ($sourceTemplateId !== null && $sourceTemplateId > 0) {
            $stmt = $this->pdo->prepare(
                "SELECT {$cols} FROM {$table} WHERE `id` = :id AND `view_type` = 'storefront_theme' "
                . 'AND `special_access` != 3 LIMIT 1'
            );
            $stmt->execute([':id' => $sourceTemplateId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM {$table} WHERE `view_type` = 'storefront_theme' "
            . 'AND `is_active` = 1 AND `special_access` != 3 ORDER BY `is_default` DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Inserts or updates the cloned child-theme record in `s_core_view_template_records`.
     *
     * @param array<string, mixed> $sourceRow
     */
    public function persistClonedTheme(
        string $slug,
        string $name,
        array $sourceRow,
        bool $setAsDefault,
        int $actorUserId,
    ): int {
        $table = SqlIdentifierValidator::quote(AppTier::from('shop')->prefix() . 'core_view_template_records');
        $safeUid = max(1, $actorUserId);
        $inTx = $this->pdo->inTransaction();
        if (!$inTx) {
            $this->pdo->beginTransaction();
        }

        try {
            if ($setAsDefault) {
                $this->pdo->exec(
                    "UPDATE {$table} SET `is_default` = 0 WHERE `view_type` = 'storefront_theme'"
                );
            }
            $templateId = $this->upsertThemeRow($table, $slug, $name, $sourceRow, $setAsDefault, $safeUid);
            if (!$inTx) {
                $this->pdo->commit();
            }

            return $templateId;
        } catch (Exception $e) {
            if (!$inTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[ClonedStorefrontThemeDatabasePersister] Persistence failed: ' . $e->getMessage());
            throw new TemplatePackageImportException('Storefront theme clone persistence failed.', 500);
        }
    }

    /**
     * @param array<string, mixed> $sourceRow
     */
    private function upsertThemeRow(
        string $table,
        string $slug,
        string $name,
        array $sourceRow,
        bool $setAsDefault,
        int $safeUid,
    ): int {
        $code = 'theme_' . $slug;
        $pkg = 'template_' . $slug;
        $find = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `code` = :code LIMIT 1");
        $find->execute([':code' => $code]);
        $existingId = $find->fetchColumn();
        $params = $this->buildParams($code, $pkg, $name, $sourceRow, $setAsDefault, $safeUid);

        if ($existingId !== false) {
            $upd = $this->pdo->prepare(
                "UPDATE {$table} SET `name` = :name, `package_code` = :pkg, `layout_mode` = :lmode, "
                . '`header_variant` = :hvar, `container_width` = :cwidth, `sticky_header` = :sticky, '
                . '`fluid_container` = :fluid, `color_primary` = :cprim, `color_accent` = :cacc, '
                . '`font_family` = :font, `twig_template` = :twig, `style_config_json` = :style, '
                . '`is_default` = :def, `is_active` = 1, `special_access` = 1 WHERE `code` = :code'
            );
            unset($params[':uid_c'], $params[':uid_o']);
            $upd->execute($params);

            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO {$table} (`code`, `name`, `package_code`, `version`, `view_type`, `target_scope`, "
            . '`layout_mode`, `header_variant`, `container_width`, `sticky_header`, `fluid_container`, '
            . '`color_primary`, `color_accent`, `font_family`, `twig_template`, `style_config_json`, '
            . '`widgets_enabled`, `is_default`, `is_active`, `special_access`, `created_by`, `owner`) VALUES ('
            . ':code, :name, :pkg, \'1.0.0\', \'storefront_theme\', \'shop\', :lmode, :hvar, :cwidth, '
            . ':sticky, :fluid, :cprim, :cacc, :font, :twig, :style, 1, :def, 1, 1, :uid_c, :uid_o)'
        );
        $ins->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $sourceRow
     * @return array<string, int|string|null>
     */
    private function buildParams(
        string $code,
        string $pkg,
        string $name,
        array $sourceRow,
        bool $setAsDefault,
        int $safeUid,
    ): array {
        $rawStyle = is_string($sourceRow['style_config_json'] ?? null) ? $sourceRow['style_config_json'] : '{}';
        $srcPkg = trim((string) ($sourceRow['package_code'] ?? ''));
        if ($srcPkg !== '' && $srcPkg !== 'custom' && $srcPkg !== $pkg) {
            $decodedStyle = json_decode($rawStyle, true);
            $styleMap = is_array($decodedStyle) ? $decodedStyle : [];
            $styleMap['parent_package_code'] ??= $srcPkg;
            $rawStyle = (string) json_encode($styleMap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return [
            ':code'   => $code,
            ':name'   => $name,
            ':pkg'    => $pkg,
            ':lmode'  => (string) ($sourceRow['layout_mode'] ?? 'full_width'),
            ':hvar'   => (string) ($sourceRow['header_variant'] ?? 'standard'),
            ':cwidth' => (string) ($sourceRow['container_width'] ?? 'container-xl'),
            ':sticky' => isset($sourceRow['sticky_header']) ? (int) $sourceRow['sticky_header'] : 1,
            ':fluid'  => isset($sourceRow['fluid_container']) ? (int) $sourceRow['fluid_container'] : 0,
            ':cprim'  => is_string($sourceRow['color_primary'] ?? null) ? $sourceRow['color_primary'] : null,
            ':cacc'   => is_string($sourceRow['color_accent'] ?? null) ? $sourceRow['color_accent'] : null,
            ':font'   => is_string($sourceRow['font_family'] ?? null) ? $sourceRow['font_family'] : null,
            ':twig'   => is_string($sourceRow['twig_template'] ?? null)
                ? $sourceRow['twig_template']
                : 'shop/layout.twig',
            ':style'  => $rawStyle,
            ':def'    => $setAsDefault ? 1 : 0,
            ':uid_c'  => $safeUid,
            ':uid_o'  => $safeUid,
        ];
    }
}
