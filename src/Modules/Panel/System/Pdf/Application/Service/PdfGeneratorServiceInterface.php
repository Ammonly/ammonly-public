<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for PDF document generation services.
 *
 * @package App\Modules\Panel\System\Pdf\Application\Service
 */
interface PdfGeneratorServiceInterface
{
    /**
     * Generates a PDF document for a single record.
     *
     * @param int                       $templateId Target template ID.
     * @param string                    $moduleName Business module name.
     * @param int                       $recordId   Primary record identifier.
     * @param array<string, mixed>|null $user       Current user identity.
     * @param array<string, mixed>      $options    Rendering options (password, certificate, etc).
     * @return array<string, string> Dictionary with filename, binary content, and mime_type.
     */
    public function generateForRecord(
        int $templateId,
        string $moduleName,
        int $recordId,
        ?array $user = null,
        array $options = []
    ): array;

    /**
     * Generates a consolidated multi-record PDF document for bulk actions.
     *
     * @param int                       $templateId Target template ID.
     * @param string                    $moduleName Business module name.
     * @param array<int>                $recordIds  List of selected record IDs.
     * @param array<string, mixed>|null $user       Current user identity.
     * @param array<string, mixed>      $options    Rendering options.
     * @return array<string, string> Dictionary with filename, binary content, and mime_type.
     */
    public function generateBulk(
        int $templateId,
        string $moduleName,
        array $recordIds,
        ?array $user = null,
        array $options = []
    ): array;

    /**
     * Renders self-contained HTML preview for in-browser modal dialog.
     *
     * @param int                       $templateId Target template ID.
     * @param string                    $moduleName Business module name.
     * @param int                       $recordId   Primary record identifier.
     * @param array<string, mixed>|null $user       Current user identity.
     * @return string Complete preview HTML string.
     */
    public function renderHtmlPreview(
        int $templateId,
        string $moduleName,
        int $recordId,
        ?array $user = null
    ): string;
}
