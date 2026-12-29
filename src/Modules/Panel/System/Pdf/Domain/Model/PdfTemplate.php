<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable PDF Template Aggregate Model.
 *
 * Encapsulates page geometry, header/footer markup, modular block definitions,
 * and security metadata for PDF generation.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Model
 */
final readonly class PdfTemplate
{
    /**
     * PdfTemplate constructor.
     *
     * @param int                  $id              Primary template ID.
     * @param string               $code            Unique machine code.
     * @param string               $name            Human-readable display name.
     * @param string               $targetModule    Associated module (e.g. tickets, global).
     * @param string               $category        Template category (e.g. document, invoice).
     * @param string               $templateScope   Template scope ('record' for single record, 'list' for listing).
     * @param string               $pageFormat      Page format size (A4, Letter, A3).
     * @param string               $pageOrientation Page orientation (portrait, landscape).
     * @param int                  $marginTop       Top margin in millimeters.
     * @param int                  $marginBottom    Bottom margin in millimeters.
     * @param int                  $marginLeft      Left margin in millimeters.
     * @param int                  $marginRight     Right margin in millimeters.
     * @param string|null          $headerHtml      Running page header HTML markup.
     * @param string|null          $footerHtml      Running page footer HTML markup.
     * @param string               $bodyHtml        Compiled HTML body content.
     * @param array<string, mixed>|null $blocksJson Modular block tree configuration.
     * @param string|null          $cssStyles       Custom stylesheet for paged media.
     * @param string               $filenamePattern Generated PDF filename pattern.
     * @param string|null          $watermarkText   Optional watermark text overlay.
     * @param string               $languageCode    Locale code (pl, en).
     * @param string|null          $description     Optional internal description notes.
     * @param bool                 $isActive        Active publication status.
     * @param int                  $recordStatus    Lifecycle state (1=active, 2=archived, 3=deleted).
     * @param string|null          $createdAt       Creation timestamp string.
     * @param string|null          $updatedAt       Update timestamp string.
     * @param int                  $createdBy       Creator user ID.
     * @param int                  $owner           Owner user ID.
     * @param array<int>|null      $coOwners        Optional co-owner user IDs.
     */
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public string $targetModule = 'global',
        public string $category = 'document',
        public string $templateScope = 'record',
        public string $pageFormat = 'A4',
        public string $pageOrientation = 'portrait',
        public int $marginTop = 15,
        public int $marginBottom = 15,
        public int $marginLeft = 15,
        public int $marginRight = 15,
        public ?string $headerHtml = null,
        public ?string $footerHtml = null,
        public string $bodyHtml = '',
        public ?array $blocksJson = null,
        public ?string $cssStyles = null,
        public string $filenamePattern = 'document_{{ record.id }}.pdf',
        public ?string $watermarkText = null,
        public string $languageCode = 'pl',
        public ?string $description = null,
        public bool $isActive = true,
        public int $recordStatus = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public int $createdBy = 1,
        public int $owner = 1,
        public ?array $coOwners = null
    ) {
    }

    /**
     * Instantiates PdfTemplate from database associative record.
     *
     * @param array<string, mixed> $row Database associative row.
     * @return self Populated PdfTemplate instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id:              (int)($row['id'] ?? 0),
            code:            (string)($row['code'] ?? ''),
            name:            (string)($row['name'] ?? ''),
            targetModule:    (string)($row['target_module'] ?? 'global'),
            category:        (string)($row['category'] ?? 'document'),
            templateScope:   (string)($row['template_scope'] ?? 'record'),
            pageFormat:      (string)($row['page_format'] ?? 'A4'),
            pageOrientation: (string)($row['page_orientation'] ?? 'portrait'),
            marginTop:       (int)($row['margin_top'] ?? 15),
            marginBottom:    (int)($row['margin_bottom'] ?? 15),
            marginLeft:      (int)($row['margin_left'] ?? 15),
            marginRight:     (int)($row['margin_right'] ?? 15),
            headerHtml:      self::nullableNonEmptyString($row['header_html'] ?? null),
            footerHtml:      self::nullableNonEmptyString($row['footer_html'] ?? null),
            bodyHtml:        (string)($row['body_html'] ?? ''),
            blocksJson:      self::decodeJsonArray($row['blocks_json'] ?? null),
            cssStyles:       self::nullableNonEmptyString($row['css_styles'] ?? null),
            filenamePattern: (string)($row['filename_pattern'] ?? 'document_{{ record.id }}.pdf'),
            watermarkText:   self::nullableNonEmptyString($row['watermark_text'] ?? null),
            languageCode:    (string)($row['language_code'] ?? 'pl'),
            description:     self::nullableNonEmptyString($row['description'] ?? null),
            isActive:        (($row['status'] ?? 'active') === 'active')
                && ((int)($row['special_access'] ?? $row['record_status'] ?? 1) === 1),
            recordStatus:    (int)($row['special_access'] ?? $row['record_status'] ?? 1),
            createdAt:       isset($row['created_at']) ? (string)$row['created_at'] : null,
            updatedAt:       isset($row['updated_at']) ? (string)$row['updated_at'] : null,
            createdBy:       (int)($row['created_by'] ?? 1),
            owner:           (int)($row['owner'] ?? 1),
            coOwners:        self::decodeJsonArray($row['co_owners'] ?? null)
        );
    }

    private static function nullableNonEmptyString(mixed $val): ?string
    {
        return isset($val) && (string)$val !== '' ? (string)$val : null;
    }

    /**
     * @return array<mixed>|null
     */
    private static function decodeJsonArray(mixed $val): ?array
    {
        if (is_array($val)) {
            return $val;
        }
        if (is_string($val) && trim($val) !== '') {
            $decoded = json_decode($val, true);
            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * Serializes aggregate to array for JSON responses and API output.
     *
     * @return array<string, mixed> Serialized dictionary.
     */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'code'             => $this->code,
            'name'             => $this->name,
            'target_module'    => $this->targetModule,
            'category'         => $this->category,
            'template_scope'   => $this->templateScope,
            'page_format'      => $this->pageFormat,
            'page_orientation' => $this->pageOrientation,
            'margin_top'       => $this->marginTop,
            'margin_bottom'    => $this->marginBottom,
            'margin_left'      => $this->marginLeft,
            'margin_right'     => $this->marginRight,
            'header_html'      => $this->headerHtml,
            'footer_html'      => $this->footerHtml,
            'body_html'        => $this->bodyHtml,
            'blocks_json'      => $this->blocksJson,
            'css_styles'       => $this->cssStyles,
            'filename_pattern' => $this->filenamePattern,
            'watermark_text'   => $this->watermarkText,
            'language_code'    => $this->languageCode,
            'description'      => $this->description,
            'is_active'        => $this->isActive,
            'record_status'    => $this->recordStatus,
            'created_at'       => $this->createdAt,
            'updated_at'       => $this->updatedAt,
            'created_by'       => $this->createdBy,
            'owner'            => $this->owner,
        ];
    }
}
