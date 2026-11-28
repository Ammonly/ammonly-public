<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use DomainException;

/**
 * Contract for querying and formatting hidden grid widgets for a given module and user context.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
interface HiddenWidgetQueryServiceInterface
{
    /**
     * Retrieves list of hidden widgets for a given target module and user scope.
     *
     * @param string $moduleName Target module unique name.
     * @param PermissionContext $context User permission context.
     * @return list<array<string, mixed>> List of hidden widget descriptors.
     * @throws DomainException|PermissionDeniedException If module does not exist or access is denied.
     */
    public function getHiddenWidgets(string $moduleName, PermissionContext $context): array;
}
