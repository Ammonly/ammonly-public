<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Pdf\Application\Service\PdfSignatureService;
use App\Modules\Pdf\Application\Service\PdfSignatureServiceInterface;
use PDO;

/**
 * Service provider for PDF template and document signature domain services.
 *
 * @package App\Modules\Pdf\Config
 */
final class PdfModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            PdfSignatureServiceInterface::class => static fn(
                PDO $pdo,
                PermissionGuard $permissionGuard
            ): PdfSignatureServiceInterface => new PdfSignatureService($pdo, null, $permissionGuard),

            PdfSignatureService::class => static fn(
                PDO $pdo,
                PermissionGuard $permissionGuard
            ): PdfSignatureService => new PdfSignatureService($pdo, null, $permissionGuard),
        ];
    }
}
