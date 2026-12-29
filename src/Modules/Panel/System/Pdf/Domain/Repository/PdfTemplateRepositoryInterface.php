<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;

/**
 * Domain Repository Contract for PDF Templates.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Repository
 */
interface PdfTemplateRepositoryInterface
{
    /**
     * Finds a PDF template by its primary key ID.
     *
     * @param int         $id             Template identifier.
     * @param string|null $prefixOverride Optional explicit tier table prefix override.
     * @return PdfTemplate|null Template model or null if not found.
     */
    public function findById(int $id, ?string $prefixOverride = null): ?PdfTemplate;

    /**
     * Finds an active PDF template by its machine code and language.
     *
     * @param string $code         Unique template code.
     * @param string $languageCode Locale code.
     * @return PdfTemplate|null Matching active template or null.
     */
    public function findByCode(string $code, string $languageCode = 'pl'): ?PdfTemplate;

    /**
     * Finds all active PDF templates applicable to a given module.
     *
     * @param string $moduleName   Module name or 'global'.
     * @param string $languageCode Locale code.
     * @return array<int, PdfTemplate> List of active templates.
     */
    public function findAllActiveByModule(string $moduleName, string $languageCode = 'pl'): array;

    /**
     * Persists or updates a PDF template record.
     *
     * @param PdfTemplate $template Aggregate to persist.
     * @return int Primary key ID of saved record.
     */
    public function save(PdfTemplate $template): int;

    /**
     * Marks template as deleted or archives record.
     *
     * @param int $id Primary ID.
     * @return bool True on successful deletion.
     */
    public function delete(int $id): bool;

    /**
     * Updates visual designer blocks and compiled CSS/HTML for a template.
     *
     * @param int         $id             Primary template ID.
     * @param string|null $blocksJson     Raw blocks JSON or null.
     * @param string      $bodyHtml       Compiled body HTML.
     * @param string|null $cssStyles      Compiled CSS styles or null.
     * @param string|null $prefixOverride Optional explicit tier table prefix override.
     * @return bool True if updated successfully.
     */
    public function updateDesignerBlocks(
        int $id,
        ?string $blocksJson,
        string $bodyHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null
    ): bool;
}
