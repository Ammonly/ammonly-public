<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use PDO;

/**
 * SQL-Backed Repository Implementation for PDF Templates across tiers (p_, h_, c_, s_).
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Repository
 */
final class SqlPdfTemplateRepository implements PdfTemplateRepositoryInterface
{
    private const string SQL_UPDATE_PREFIX = 'UPDATE ';
    private const string SELECT_FIELDS = '`id`, `code`, `name`, `target_module`, `category`, `template_scope`, '
        . '`page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`, '
        . '`header_html`, `footer_html`, `body_html`, `blocks_json`, `css_styles`, `filename_pattern`, '
        . '`watermark_text`, `language_code`, `description`, `status`, `special_access`, '
        . '`created_at`, `updated_at`, `created_by`, `owner`';

    private string $tableName;
    private string $tablePrefix;

    /**
     * SqlPdfTemplateRepository constructor.
     *
     * @param PDO|null                              $pdo         Active PDO connection instance.
     * @param string|null                           $tablePrefix Database table prefix (resolves dynamically if null).
     * @param AdminTierContextServiceInterface|null $tierContext Optional tier context service for Panel switching.
     */
    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private readonly ?AdminTierContextServiceInterface $tierContext = null
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tableName = $this->resolveTableName();
    }

    /**
     * Creates an instance scoped to a specific architectural tier.
     */
    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix(), $this->tierContext);
    }

    /**
     * Creates an instance scoped to a specific table prefix.
     */
    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix, $this->tierContext);
    }

    /**
     * Resolves active tier table name strictly without cross-tier fallback probing.
     */
    private function resolveTableName(): string
    {
        $candidate = $this->tablePrefix . 'mod_pdf_template_records';
        SqlIdentifierValidator::assertIdentifier($candidate);

        return $candidate;
    }

    /**
     * Resolves quoted target table name for an optional tier prefix override.
     */
    private function resolveQuotedTargetTable(?string $prefixOverride = null): string
    {
        $prefix = $prefixOverride;
        $panelPrefix = AppTier::panel()->prefix();
        $isPanel = $this->tablePrefix === $panelPrefix;
        if (($prefix === null || $prefix === '') && $this->tierContext !== null && $isPanel) {
            $prefix = $this->tierContext->getActiveTier()->prefix();
        }

        if ($prefix !== null && $prefix !== '') {
            $candidate = $prefix . 'mod_pdf_template_records';
            if (SqlIdentifierValidator::isValid($candidate)) {
                return SqlIdentifierValidator::quote($candidate);
            }
        }

        return SqlIdentifierValidator::quote($this->tableName);
    }

    /**
     * Builds base SELECT query string.
     *
     * @param string|null $prefixOverride Optional explicit tier table prefix override.
     * @return string
     */
    private function baseSelect(?string $prefixOverride = null): string
    {
        $quotedTable = $this->resolveQuotedTargetTable($prefixOverride);
        $rawTable = trim($quotedTable, '`');
        $coSelect = $this->pdo !== null
            ? (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
                ->selectOrNull($this->pdo, $rawTable, $quotedTable)
            : 'NULL AS `co_owners`';

        return 'SELECT ' . self::SELECT_FIELDS . ', ' . $coSelect . ' FROM ' . $quotedTable . ' ';
    }

    /**
     * {@inheritdoc}
     */
    public function findById(int $id, ?string $prefixOverride = null): ?PdfTemplate
    {
        if ($this->pdo === null) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            $this->baseSelect($prefixOverride)
            . "WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? PdfTemplate::fromRow($row) : null;
    }

    /**
     * Finds an active PDF template by its machine code and language.
     *
     * @param string $code         Unique template code.
     * @param string $languageCode Locale code.
     * @return PdfTemplate|null Matching active template or null.
     */
    public function findByCode(string $code, string $languageCode = 'pl'): ?PdfTemplate
    {
        if ($this->pdo === null) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            $this->baseSelect()
            . 'WHERE `code` = :code AND `language_code` = :lang '
            . "AND `status` = 'active' AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':code' => $code, ':lang' => $languageCode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? PdfTemplate::fromRow($row) : null;
    }

    /**
     * Finds all active PDF templates applicable to a given module.
     *
     * @param string $moduleName   Module name or 'global'.
     * @param string $languageCode Locale code.
     * @return array<int, PdfTemplate> List of active templates.
     */
    public function findAllActiveByModule(string $moduleName, string $languageCode = 'pl'): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $normalizedModule = strtolower(trim($moduleName));
        $stmt = $this->pdo->prepare(
            $this->baseSelect()
            . "WHERE (`target_module` = :mod OR `target_module` = 'global') "
            . "AND `language_code` = :lang AND `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `name` ASC'
        );
        $stmt->execute([':mod' => $normalizedModule, ':lang' => $languageCode]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $templates = [];
        foreach ($rows as $row) {
            $templates[] = PdfTemplate::fromRow($row);
        }

        return $templates;
    }

    /**
     * Persists or updates a PDF template record.
     *
     * @param PdfTemplate $template Aggregate to persist.
     * @return int Primary key ID of saved record.
     */
    public function save(PdfTemplate $template): int
    {
        if ($this->pdo === null) {
            return 0;
        }

        if ($template->id > 0) {
            return $this->updateRecord($template);
        }

        return $this->insertRecord($template);
    }

    /**
     * Marks template as deleted.
     *
     * @param int $id Primary ID.
     * @return bool True on successful deletion.
     */
    public function delete(int $id): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        $quotedTable = SqlIdentifierValidator::quote($this->tableName);
        $stmt = $this->pdo->prepare(
            self::SQL_UPDATE_PREFIX . $quotedTable . ' SET `special_access` = 3 WHERE `id` = :id'
        );

        return $stmt->execute([':id' => $id]);
    }

    /**
     * Inserts new template record.
     *
     * @param PdfTemplate $template Template model.
     * @return int Inserted ID.
     */
    private function insertRecord(PdfTemplate $template): int
    {
        $quotedTable = SqlIdentifierValidator::quote($this->tableName);
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $quotedTable . ' '
            . '(`code`, `name`, `target_module`, `category`, `template_scope`, `page_format`, `page_orientation`, '
            . ' `margin_top`, `margin_bottom`, `margin_left`, `margin_right`, `header_html`, `footer_html`, '
            . ' `body_html`, `blocks_json`, `css_styles`, `filename_pattern`, `watermark_text`, `language_code`, '
            . ' `description`, `status`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:code, :name, :target_mod, :cat, :scope, :pfmt, :pori, :mtop, :mbot, :mleft, :mright, :hdr, '
            . ' :ftr, :bdy, :blks, :css, :fn, :wm, :lang, :desc, :status, :spec, :cb, :own)'
        );

        $stmt->execute([
            ':code'       => $template->code,
            ':name'       => $template->name,
            ':target_mod' => $template->targetModule,
            ':cat'        => $template->category,
            ':scope'      => $template->templateScope,
            ':pfmt'       => $template->pageFormat,
            ':pori'       => $template->pageOrientation,
            ':mtop'       => $template->marginTop,
            ':mbot'       => $template->marginBottom,
            ':mleft'      => $template->marginLeft,
            ':mright'     => $template->marginRight,
            ':hdr'        => $template->headerHtml,
            ':ftr'        => $template->footerHtml,
            ':bdy'        => $template->bodyHtml,
            ':blks'       => $template->blocksJson !== null ? json_encode($template->blocksJson) : null,
            ':css'        => $template->cssStyles,
            ':fn'         => $template->filenamePattern,
            ':wm'         => $template->watermarkText,
            ':lang'       => $template->languageCode,
            ':desc'       => $template->description,
            ':status'     => $template->isActive ? 'active' : 'inactive',
            ':spec'       => $template->recordStatus,
            ':cb'         => $template->createdBy,
            ':own'        => $template->owner,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Updates existing template record.
     *
     * @param PdfTemplate $template Template model.
     * @return int Template ID.
     */
    private function updateRecord(PdfTemplate $template): int
    {
        $quotedTable = SqlIdentifierValidator::quote($this->tableName);
        $stmt = $this->pdo->prepare(
            self::SQL_UPDATE_PREFIX . $quotedTable . ' SET '
            . '`code` = :code, `name` = :name, `target_module` = :target_mod, `category` = :cat, '
            . '`template_scope` = :scope, `page_format` = :pfmt, `page_orientation` = :pori, '
            . '`margin_top` = :mtop, `margin_bottom` = :mbot, `margin_left` = :mleft, `margin_right` = :mright, '
            . '`header_html` = :hdr, `footer_html` = :ftr, `body_html` = :bdy, `blocks_json` = :blks, '
            . '`css_styles` = :css, `filename_pattern` = :fn, `watermark_text` = :wm, `language_code` = :lang, '
            . '`description` = :desc, `status` = :status, `special_access` = :spec WHERE `id` = :id'
        );

        $stmt->execute([
            ':id'         => $template->id,
            ':code'       => $template->code,
            ':name'       => $template->name,
            ':target_mod' => $template->targetModule,
            ':cat'        => $template->category,
            ':scope'      => $template->templateScope,
            ':pfmt'       => $template->pageFormat,
            ':pori'       => $template->pageOrientation,
            ':mtop'       => $template->marginTop,
            ':mbot'       => $template->marginBottom,
            ':mleft'      => $template->marginLeft,
            ':mright'     => $template->marginRight,
            ':hdr'        => $template->headerHtml,
            ':ftr'        => $template->footerHtml,
            ':bdy'        => $template->bodyHtml,
            ':blks'       => $template->blocksJson !== null ? json_encode($template->blocksJson) : null,
            ':css'        => $template->cssStyles,
            ':fn'         => $template->filenamePattern,
            ':wm'         => $template->watermarkText,
            ':lang'       => $template->languageCode,
            ':desc'       => $template->description,
            ':status'     => $template->isActive ? 'active' : 'inactive',
            ':spec'       => $template->recordStatus,
        ]);

        return $template->id;
    }

    /**
     * {@inheritdoc}
     */
    public function updateDesignerBlocks(
        int $id,
        ?string $blocksJson,
        string $bodyHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null
    ): bool {
        if ($this->pdo === null) {
            return false;
        }

        $quotedTable = $this->resolveQuotedTargetTable($prefixOverride);
        $stmt = $this->pdo->prepare(
            self::SQL_UPDATE_PREFIX . $quotedTable . ' SET `blocks_json` = :blocks, `body_html` = :html, '
            . '`css_styles` = :css, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id'
        );

        return $stmt->execute([
            ':blocks' => $blocksJson,
            ':html'   => $bodyHtml,
            ':css'    => $cssStyles,
            ':id'     => $id,
        ]);
    }
}
