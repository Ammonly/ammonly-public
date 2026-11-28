<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Interface for central CRUD API action creators.
 *
 * @package App\Core\Engine\Application\Service\Contract
 */
interface EngineCrudApiInterface
{
    /**
     * Executes create operation for specified module.
     *
     * @param ServerRequestInterface $request
     * @param string                 $module
     * @param PermissionContext      $context
     * @return ResponseInterface
     */
    public function actionCreate(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context
    ): ResponseInterface;
}
