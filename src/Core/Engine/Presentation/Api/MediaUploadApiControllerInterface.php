<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Interface for Media Upload API Controller.
 *
 * @package App\Core\Engine\Presentation\Api
 */
interface MediaUploadApiControllerInterface
{
    /**
     * Handles upload of one or multiple image files.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param PermissionContext|null $context Active permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionUpload(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface;
}
