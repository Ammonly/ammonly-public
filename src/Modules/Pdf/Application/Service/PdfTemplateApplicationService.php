<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;

/**
 * Application service exposing PDF template lookup and visual designer persistence use cases to presentation
 * controllers (authorization stays with the calling `PdfWebAccessGuard`).
 */
final readonly class PdfTemplateApplicationService
{
    public function __construct(private PdfTemplateRepositoryInterface $templateRepository)
    {
    }

    /** Finds a PDF template by ID, optionally within an explicit tier table prefix. */
    public function findTemplate(int $templateId, ?string $prefixOverride = null): ?PdfTemplate
    {
        return $this->templateRepository->findById($templateId, $prefixOverride);
    }

    /**
     * Lists active PDF templates applicable to the given module (module-specific and global).
     *
     * @return array<int, PdfTemplate>
     */
    public function listActiveTemplatesForModule(string $moduleName): array
    {
        return $this->templateRepository->findAllActiveByModule($moduleName);
    }

    /** Persists visual designer blocks with compiled HTML/CSS for an already authorized template. */
    public function saveDesignerBlocks(
        int $templateId,
        ?string $blocksJson,
        string $compiledHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null
    ): bool {
        return $this->templateRepository->updateDesignerBlocks(
            $templateId,
            $blocksJson,
            $compiledHtml,
            $cssStyles,
            $prefixOverride
        );
    }
}
