<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Service interface for persisting handwritten canvas signature data.
 *
 * @package App\Modules\Panel\System\Pdf\Application\Service
 */
interface PdfSignatureServiceInterface
{
    /**
     * Persists signature data URI into target module record if compatible column exists.
     *
     * @param string                 $module        Module name.
     * @param int                    $recordId      Record identifier.
     * @param string                 $signatureData Base64 Data URI string.
     * @param PermissionContext|null $context       Optional actor security context.
     * @return bool True if persisted, false otherwise.
     */
    public function persistSignature(
        string $module,
        int $recordId,
        string $signatureData,
        ?PermissionContext $context = null
    ): bool;
}
