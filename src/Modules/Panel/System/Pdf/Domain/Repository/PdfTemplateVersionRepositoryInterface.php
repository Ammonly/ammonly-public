<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplateVersion;

/**
 * Repository Contract for PDF Template Version Snapshots.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Repository
 */
interface PdfTemplateVersionRepositoryInterface
{
    /**
     * Creates a new historical revision snapshot for the given template.
     *
     * @param PdfTemplate $template   Target template model.
     * @param string|null $summary    Optional change summary description.
     * @param int         $userId     Author user ID.
     * @return PdfTemplateVersion Persisted version snapshot.
     */
    public function createVersion(PdfTemplate $template, ?string $summary = null, int $userId = 1): PdfTemplateVersion;

    /**
     * Lists all historical revision snapshots for the given template.
     *
     * @param int $templateId Parent template ID.
     * @return array<int, PdfTemplateVersion> Historical snapshots ordered descending by version number.
     */
    public function findVersionsByTemplateId(int $templateId): array;

    /**
     * Finds a specific version snapshot by its primary identifier.
     *
     * @param int $versionId Version snapshot ID.
     * @return PdfTemplateVersion|null Found snapshot or null.
     */
    public function findById(int $versionId): ?PdfTemplateVersion;

    /**
     * Restores a past revision snapshot back into the active template.
     *
     * @param int $templateId Target template ID.
     * @param int $versionId  Version snapshot to restore.
     * @param int $userId     User initiating the rollback.
     * @return PdfTemplate Updated active template.
     */
    public function rollbackToVersion(int $templateId, int $versionId, int $userId = 0): PdfTemplate;
}
