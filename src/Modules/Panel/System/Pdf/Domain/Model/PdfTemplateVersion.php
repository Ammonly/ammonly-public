<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable PDF Template Version Snapshot Model.
 *
 * Preserves historical revisions of template blocks, body HTML, header/footer,
 * and custom stylesheets for auditing and one-click rollback.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Model
 */
final readonly class PdfTemplateVersion
{
    /**
     * PdfTemplateVersion constructor.
     *
     * @param int                       $id            Primary version snapshot ID.
     * @param int                       $templateId    Referenced parent template ID.
     * @param int                       $versionNumber Sequential revision number.
     * @param string|null               $changeSummary Description of changes in this version.
     * @param array<string, mixed>|null $blocksJson    Serialized visual block configuration.
     * @param string                    $bodyHtml      Compiled HTML body content.
     * @param string|null               $headerHtml    Running header HTML markup.
     * @param string|null               $footerHtml    Running footer HTML markup.
     * @param string|null               $cssStyles     Custom CSS stylesheet.
     * @param int                       $recordStatus  Lifecycle status.
     * @param string                    $createdAt     Snapshot timestamp.
     * @param int                       $createdBy     Author user ID.
     */
    public function __construct(
        public int $id,
        public int $templateId,
        public int $versionNumber,
        public ?string $changeSummary = null,
        public ?array $blocksJson = null,
        public string $bodyHtml = '',
        public ?string $headerHtml = null,
        public ?string $footerHtml = null,
        public ?string $cssStyles = null,
        public int $recordStatus = 1,
        public string $createdAt = '',
        public int $createdBy = 1
    ) {
    }

    /**
     * Instantiates version snapshot from raw database array.
     *
     * @param array<string, mixed> $data Raw database associative row.
     * @return self Populated version model.
     */
    public static function fromDatabaseRow(array $data): self
    {
        $blocks = null;
        if (isset($data['blocks_json']) && is_string($data['blocks_json']) && trim($data['blocks_json']) !== '') {
            $blocks = json_decode($data['blocks_json'], true);
        } elseif (isset($data['blocks_json']) && is_array($data['blocks_json'])) {
            $blocks = $data['blocks_json'];
        }

        return new self(
            id: (int)($data['id'] ?? 0),
            templateId: (int)($data['template_id'] ?? 0),
            versionNumber: (int)($data['version_number'] ?? 1),
            changeSummary: isset($data['change_summary']) ? (string)$data['change_summary'] : null,
            blocksJson: is_array($blocks) ? $blocks : null,
            bodyHtml: (string)($data['body_html'] ?? ''),
            headerHtml: isset($data['header_html']) ? (string)$data['header_html'] : null,
            footerHtml: isset($data['footer_html']) ? (string)$data['footer_html'] : null,
            cssStyles: isset($data['css_styles']) ? (string)$data['css_styles'] : null,
            recordStatus: (int)($data['special_access'] ?? $data['record_status'] ?? 1),
            createdAt: (string)($data['created_at'] ?? ''),
            createdBy: (int)($data['created_by'] ?? 1)
        );
    }
}
