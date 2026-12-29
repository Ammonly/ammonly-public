<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Panel\System\Pdf\Application\Service\PdfSignatureService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfSignatureServiceInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfTemplateApplicationService;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfEntityRecordRepositoryInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfQueueRepositoryInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateVersionRepositoryInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfEntityRecordRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfQueueRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfTemplateRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfTemplateVersionRepository;
use PDO;

/**
 * Service provider for PDF template and document signature domain services.
 *
 * @package App\Modules\Panel\System\Pdf\Config
 */
final class PdfModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            SqlPdfEntityRecordRepository::class => static fn(
                PDO $pdo,
            ): SqlPdfEntityRecordRepository => new SqlPdfEntityRecordRepository($pdo),

            PdfEntityRecordRepositoryInterface::class => static fn(
                SqlPdfEntityRecordRepository $repo,
            ): PdfEntityRecordRepositoryInterface => $repo,

            SqlPdfQueueRepository::class => static fn(
                PDO $pdo,
            ): SqlPdfQueueRepository => new SqlPdfQueueRepository($pdo),

            PdfQueueRepositoryInterface::class => static fn(
                SqlPdfQueueRepository $repo,
            ): PdfQueueRepositoryInterface => $repo,

            SqlPdfTemplateRepository::class => static fn(
                PDO $pdo,
            ): SqlPdfTemplateRepository => new SqlPdfTemplateRepository($pdo),

            PdfTemplateRepositoryInterface::class => static fn(
                SqlPdfTemplateRepository $repo,
            ): PdfTemplateRepositoryInterface => $repo,

            SqlPdfTemplateVersionRepository::class => static fn(
                PDO $pdo,
            ): SqlPdfTemplateVersionRepository => new SqlPdfTemplateVersionRepository($pdo),

            PdfTemplateVersionRepositoryInterface::class => static fn(
                SqlPdfTemplateVersionRepository $repo,
            ): PdfTemplateVersionRepositoryInterface => $repo,

            PdfTemplateApplicationService::class => static fn(
                PdfTemplateRepositoryInterface $templateRepo,
                ?PdfTemplateVersionRepositoryInterface $versionRepo = null,
            ): PdfTemplateApplicationService => new PdfTemplateApplicationService($templateRepo, $versionRepo),

            PdfSignatureServiceInterface::class => static fn(
                PDO $pdo,
                PermissionGuard $permissionGuard,
            ): PdfSignatureServiceInterface => new PdfSignatureService(
                new SqlPdfEntityRecordRepository($pdo),
                null,
                $permissionGuard
            ),

            PdfSignatureService::class => static fn(
                PDO $pdo,
                PermissionGuard $permissionGuard,
            ): PdfSignatureService => new PdfSignatureService(
                new SqlPdfEntityRecordRepository($pdo),
                null,
                $permissionGuard
            ),
        ];
    }
}
