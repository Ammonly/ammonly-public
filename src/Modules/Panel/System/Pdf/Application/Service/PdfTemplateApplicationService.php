<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateVersionRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service exposing PDF template lookup, visual designer persistence, and version rollback use cases.
 */
final readonly class PdfTemplateApplicationService
{
    public function __construct(
        private PdfTemplateRepositoryInterface $templateRepository,
        private ?PdfTemplateVersionRepositoryInterface $versionRepository = null,
    ) {
    }

    /**
     * Adapts an existing service instance or repository contracts into a unified application service.
     */
    public static function fromSources(object $templateSource, ?object $versionSource = null): self
    {
        $verRepo = $versionSource instanceof PdfTemplateVersionRepositoryInterface ? $versionSource : null;
        if ($templateSource instanceof self) {
            return $verRepo !== null ? new self($templateSource->templateRepository, $verRepo) : $templateSource;
        }
        if ($templateSource instanceof PdfTemplateRepositoryInterface) {
            return new self($templateSource, $verRepo);
        }

        throw new InvalidArgumentException('Unsupported PDF template persistence source provided.');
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
    public function listActiveTemplatesForModule(string $moduleName, string $languageCode = 'pl'): array
    {
        return $this->templateRepository->findAllActiveByModule($moduleName, $languageCode);
    }

    public function hasVersionSupport(): bool
    {
        return $this->versionRepository !== null;
    }

    /**
     * Lists immutable version metadata snapshots for the specified template ID.
     *
     * @return list<array{
     *     id: ?int,
     *     version_number: int,
     *     change_summary: string,
     *     created_at: ?string,
     *     created_by: int
     * }>
     */
    public function listTemplateVersions(int $templateId): array
    {
        if ($this->versionRepository === null) {
            return [];
        }

        $data = [];
        foreach ($this->versionRepository->findVersionsByTemplateId($templateId) as $v) {
            $data[] = [
                'id'             => $v->id,
                'version_number' => $v->versionNumber,
                'change_summary' => $v->changeSummary,
                'created_at'     => $v->createdAt,
                'created_by'     => $v->createdBy,
            ];
        }

        return $data;
    }

    /**
     * Restores a PDF template to a previously recorded version snapshot.
     */
    public function rollbackTemplateVersion(int $templateId, int $versionId, int $actorUserId): PdfTemplate
    {
        if ($this->versionRepository === null) {
            throw new InvalidArgumentException('Version repository unavailable.');
        }

        return $this->versionRepository->rollbackToVersion($templateId, $versionId, $actorUserId);
    }

    /** Persists visual designer blocks with compiled HTML/CSS for an already authorized template. */
    public function saveDesignerBlocks(
        int $templateId,
        ?string $blocksJson,
        string $compiledHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null,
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
