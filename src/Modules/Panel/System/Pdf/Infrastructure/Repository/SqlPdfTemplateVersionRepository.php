<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplateVersion;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateVersionRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * SQL-Backed Repository Implementation for PDF Template Versions.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Repository
 */
final class SqlPdfTemplateVersionRepository implements PdfTemplateVersionRepositoryInterface
{
    private const string SELECT_FIELDS = '`id`, `template_id`, `version_number`, `change_summary`, '
        . '`blocks_json`, `body_html`, `header_html`, `footer_html`, `css_styles`, `special_access`, '
        . '`created_at`, `created_by`';

    private string $tableName;
    private string $tablePrefix;

    /**
     * SqlPdfTemplateVersionRepository constructor.
     *
     * @param PDO|null                            $pdo          PDO connection.
     * @param PdfTemplateRepositoryInterface|null $templateRepo Parent template repository.
     * @param string|null                         $tablePrefix  Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        private ?PDO $pdo = null,
        private ?PdfTemplateRepositoryInterface $templateRepo = null,
        ?string $tablePrefix = null
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->templateRepo = $templateRepo ?? new SqlPdfTemplateRepository($this->pdo, $this->tablePrefix);
        $this->tableName = $this->resolveTableName();
    }

    /**
     * Creates an instance scoped to a specific architectural tier.
     */
    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, null, $tier->prefix());
    }

    /**
     * Creates an instance scoped to a specific table prefix.
     */
    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, null, $prefix);
    }

    /**
     * Resolves existing table name for PDF template versions with candidate fallback support.
     */
    private function resolveTableName(): string
    {
        return $this->tablePrefix . 'mod_pdf_template_versions_records';
    }

    /**
     * {@inheritdoc}
     */
    public function createVersion(
        PdfTemplate $template,
        ?string $summary = null,
        int $userId = 1
    ): PdfTemplateVersion {
        if ($this->pdo === null) {
            return new PdfTemplateVersion(
                id: 1,
                templateId: $template->id,
                versionNumber: 1,
                changeSummary: $summary,
                blocksJson: $template->blocksJson,
                bodyHtml: $template->bodyHtml,
                headerHtml: $template->headerHtml,
                footerHtml: $template->footerHtml,
                cssStyles: $template->cssStyles,
                recordStatus: 1,
                createdAt: date('Y-m-d H:i:s'),
                createdBy: $userId
            );
        }

        $quotedVersions = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tableName);
        $quotedTemplates = \App\Core\Database\Security\SqlIdentifierValidator::quote(
            $this->tablePrefix . 'mod_pdf_template_records'
        );
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $isMysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
            if ($isMysql) {
                $lockStmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTemplates} WHERE `id` = :tid FOR UPDATE");
                $lockStmt->execute([':tid' => $template->id]);
                $lockStmt->closeCursor();
            }

            $stmtMax = $this->pdo->prepare(
                "SELECT COALESCE(MAX(`version_number`), 0) FROM {$quotedVersions} WHERE `template_id` = :tid"
            );
            $stmtMax->execute([':tid' => $template->id]);
            $maxVer = (int) $stmtMax->fetchColumn();
            $nextVer = $maxVer + 1;

            $blocksString = $template->blocksJson !== null
                ? json_encode($template->blocksJson, JSON_THROW_ON_ERROR)
                : null;

            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quotedVersions} ("
                . '`template_id`, `version_number`, `change_summary`, `blocks_json`, `body_html`, '
                . '`header_html`, `footer_html`, `css_styles`, `created_by`'
                . ') VALUES (:tid, :vnum, :summary, :blocks, :body, :header, :footer, :css, :uid)'
            );

            $stmt->execute([
                ':tid'     => $template->id,
                ':vnum'    => $nextVer,
                ':summary' => $summary,
                ':blocks'  => $blocksString,
                ':body'    => $template->bodyHtml,
                ':header'  => $template->headerHtml,
                ':footer'  => $template->footerHtml,
                ':css'     => $template->cssStyles,
                ':uid'     => $userId,
            ]);

            $newId = (int) $this->pdo->lastInsertId();
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return new PdfTemplateVersion(
            id: $newId,
            templateId: $template->id,
            versionNumber: $nextVer,
            changeSummary: $summary,
            blocksJson: $template->blocksJson,
            bodyHtml: $template->bodyHtml,
            headerHtml: $template->headerHtml,
            footerHtml: $template->footerHtml,
            cssStyles: $template->cssStyles,
            recordStatus: 1,
            createdAt: date('Y-m-d H:i:s'),
            createdBy: $userId
        );
    }

    /**
     * {@inheritdoc}
     */
    public function findVersionsByTemplateId(int $templateId): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tableName);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_FIELDS . " FROM {$quotedTable} "
            . 'WHERE `template_id` = :tid ORDER BY `version_number` DESC'
        );
        $stmt->execute([':tid' => $templateId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $versions = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $versions[] = PdfTemplateVersion::fromDatabaseRow($row);
            }
        }

        return $versions;
    }

    /**
     * {@inheritdoc}
     */
    public function findById(int $versionId): ?PdfTemplateVersion
    {
        if ($this->pdo === null) {
            return null;
        }

        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tableName);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_FIELDS . " FROM {$quotedTable} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $versionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? PdfTemplateVersion::fromDatabaseRow($row) : null;
    }

    /**
     * {@inheritdoc}
     */
    public function rollbackToVersion(int $templateId, int $versionId, int $userId = 0): PdfTemplate
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Template version rollback requires a positive actor user ID.');
        }
        $version = $this->findById($versionId);
        if ($version === null || $version->templateId !== $templateId) {
            throw new InvalidArgumentException(
                "PDF Version ID {$versionId} does not belong to Template ID {$templateId}."
            );
        }

        if ($this->pdo !== null) {
            $blocksString = $version->blocksJson !== null
                ? json_encode($version->blocksJson, JSON_THROW_ON_ERROR)
                : null;

            $targetTable = \App\Core\Database\Security\SqlIdentifierValidator::quote(
                $this->tablePrefix . 'mod_pdf_template_records'
            );
            $stmt = $this->pdo->prepare(
                "UPDATE {$targetTable} SET "
                . '`body_html` = :body, `header_html` = :header, `footer_html` = :footer, '
                . '`blocks_json` = :blocks, `css_styles` = :css, `updated_at` = NOW(6) '
                . 'WHERE `id` = :id LIMIT 1'
            );
            $stmt->execute([
                ':body'   => $version->bodyHtml,
                ':header' => $version->headerHtml,
                ':footer' => $version->footerHtml,
                ':blocks' => $blocksString,
                ':css'    => $version->cssStyles,
                ':id'     => $templateId,
            ]);
        }

        $updated = $this->templateRepo?->findById($templateId);
        if ($updated === null) {
            throw new InvalidArgumentException("Failed to reload template ID {$templateId} after rollback.");
        }

        $this->createVersion(
            $updated,
            sprintf('Rollback to revision #%d', $version->versionNumber),
            $userId
        );

        return $updated;
    }
}
