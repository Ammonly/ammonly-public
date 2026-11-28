<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use Exception;

/**
 * Trait providing shared metadata cache invalidation helpers.
 *
 * @package App\Core\Engine\Presentation\Api
 */
trait ModuleConfigApiControllerTrait
{
    /**
     * Safely invalidates metadata repository cache when available.
     *
     * @param MetadataRepositoryInterface|null $metadataRepo Metadata repository instance.
     * @param int|null                         $moduleId     Optional module ID.
     */
    protected function invalidateMetadataCache(
        ?MetadataRepositoryInterface $metadataRepo,
        ?int $moduleId = null
    ): void {
        if ($metadataRepo !== null) {
            try {
                $metadataRepo->clearCache($moduleId);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }
}
