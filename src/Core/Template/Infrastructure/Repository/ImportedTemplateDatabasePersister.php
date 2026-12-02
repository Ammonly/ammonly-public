<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Template\Application\Importer\TemplateManifestAndAssetParser;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Persists transpiled shell template records (`{tier_prefix}core_view_template_records`)
 * and declared template positions (`{tier_prefix}core_layout_records`) atomically in a DB transaction.
 */
final readonly class ImportedTemplateDatabasePersister
{
    private const string TWIG_EXT = '.twig';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * @param array<string, mixed>  $manifest
     * @param array<string, string> $compiledFiles
     */
    public function persist(
        AppTier $tier,
        array $manifest,
        array $compiledFiles,
        bool $usesFa,
        int $actorUserId,
    ): int {
        $slug = (string) $manifest['slug'];
        if ($slug === '' || TemplateManifestAndAssetParser::isReservedThemeSlug($slug)) {
            throw new TemplatePackageImportException('Reserved built-in theme slug cannot be overwritten.', 422);
        }

        $prefix = $tier->prefix();
        $vtTable = SqlIdentifierValidator::quote($prefix . 'core_view_template_records');
        $posTable = SqlIdentifierValidator::quote($prefix . 'core_layout_records');
        $safeUid = max(1, $actorUserId);

        $inTx = $this->pdo->inTransaction();
        if (!$inTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $templateId = $this->upsertViewTemplateRecord(
                $vtTable,
                $slug,
                $manifest,
                $compiledFiles,
                $usesFa,
                $safeUid
            );
            $this->replaceThemePositions($posTable, $slug, (array) $manifest['positions'], $safeUid);

            if (!$inTx) {
                $this->pdo->commit();
            }

            return $templateId;
        } catch (Exception $e) {
            if (!$inTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[ImportedTemplateDatabasePersister] Database persistence failed: ' . $e->getMessage());
            throw new TemplatePackageImportException('Template database persistence failed.', 500);
        }
    }

    /**
     * @param array<string, mixed>  $manifest
     * @param array<string, string> $compiledFiles
     */
    private function upsertViewTemplateRecord(
        string $vtTable,
        string $slug,
        array $manifest,
        array $compiledFiles,
        bool $usesFa,
        int $safeUid,
    ): int {
        $code = 'imported_' . $slug;
        $find = $this->pdo->prepare("SELECT `id` FROM {$vtTable} WHERE `code` = :code LIMIT 1");
        $find->execute([':code' => $code]);
        $existingId = $find->fetchColumn();
        $params = $this->buildTemplateParams($slug, $code, $manifest, $compiledFiles, $usesFa, $safeUid);

        if ($existingId !== false) {
            $upd = $this->pdo->prepare(
                "UPDATE {$vtTable} SET `name` = :name, `package_code` = :pkg, `version` = :ver, "
                . '`twig_template` = :main, `login_twig_template` = :login, `component_twig_template` = :comp, '
                . '`error_twig_template` = :err, `sticky_header` = :sticky, `fluid_container` = :fluid, '
                . '`color_primary` = :cprim, `style_config_json` = :style, `params_schema_json` = :schema, '
                . '`layout_json` = :layout, `description` = :desc, `updated_by` = :uid, `is_active` = 1, '
                . '`special_access` = 1 WHERE `code` = :code'
            );
            $upd->execute($params);

            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO {$vtTable} (`name`, `code`, `view_type`, `package_code`, `version`, "
            . '`twig_template`, `login_twig_template`, `component_twig_template`, `error_twig_template`, '
            . '`sticky_header`, `fluid_container`, `color_primary`, `style_config_json`, '
            . '`params_schema_json`, `layout_json`, `description`, `widgets_enabled`, `is_default`, '
            . '`is_active`, `special_access`, `owner`, `created_by`) VALUES ('
            . ':name, :code, \'tier_shell\', :pkg, :ver, :main, :login, :comp, :err, :sticky, :fluid, '
            . ':cprim, :style, :schema, :layout, :desc, 1, 0, 1, 1, :uid, :uid_c)'
        );
        $ins->execute($params + [':uid_c' => $safeUid]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed>  $manifest
     * @param array<string, string> $compiledFiles
     * @return array<string, mixed>
     */
    private function buildTemplateParams(
        string $slug,
        string $code,
        array $manifest,
        array $compiledFiles,
        bool $usesFa,
        int $safeUid,
    ): array {
        $ns = '@tier_templates/' . $slug . '/';
        $style = array_merge((array) $manifest['default_params'], ['uses_fontawesome' => $usesFa]);
        $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $loginKey = 'login' . self::TWIG_EXT;
        $compKey = 'component' . self::TWIG_EXT;
        $errKey = 'error' . self::TWIG_EXT;

        return [
            ':name'   => (string) $manifest['name'],
            ':code'   => $code,
            ':pkg'    => $code,
            ':ver'    => (string) $manifest['version'],
            ':main'   => $ns . 'index' . self::TWIG_EXT,
            ':login'  => isset($compiledFiles[$loginKey]) ? ($ns . $loginKey) : null,
            ':comp'   => isset($compiledFiles[$compKey]) ? ($ns . $compKey) : null,
            ':err'    => isset($compiledFiles[$errKey]) ? ($ns . $errKey) : null,
            ':sticky' => !empty($style['sticky_header']) ? 1 : 0,
            ':fluid'  => !empty($style['fluid_container']) ? 1 : 0,
            ':cprim'  => is_string($style['color_primary'] ?? null) ? $style['color_primary'] : null,
            ':style'  => (string) json_encode($style, $jsonFlags),
            ':schema' => (string) json_encode($manifest['params_schema'], $jsonFlags),
            ':layout' => (string) json_encode(['zones' => $manifest['positions']], JSON_UNESCAPED_SLASHES),
            ':desc'   => (string) $manifest['description'],
            ':uid'    => $safeUid,
        ];
    }

    /** @param array<mixed> $positions */
    private function replaceThemePositions(string $posTable, string $slug, array $positions, int $safeUid): void
    {
        $delPos = $this->pdo->prepare("DELETE FROM {$posTable} WHERE `theme_name` = :theme");
        $delPos->execute([':theme' => $slug]);
        $insPos = $this->pdo->prepare(
            "INSERT INTO {$posTable} (`theme_name`, `position_code`, `display_name`, `created_by`, `owner`) "
            . 'VALUES (:theme, :pos, :disp, :uid1, :uid2)'
        );
        foreach ($positions as $posCode) {
            $codeStr = (string) $posCode;
            $insPos->execute([
                ':theme' => $slug,
                ':pos'   => $codeStr,
                ':disp'  => ucwords(str_replace(['-', '_'], ' ', $codeStr)),
                ':uid1'  => $safeUid,
                ':uid2'  => $safeUid,
            ]);
        }
    }
}
