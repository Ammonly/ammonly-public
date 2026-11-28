<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for field-level visibility policy filtering based on profile permissions.
 *
 * @package App\Core\Engine\Application\Security
 */
interface FieldVisibilityPolicyInterface
{
    /**
     * Filters visible fields according to caller profile permissions.
     *
     * @param string $moduleName Target module name.
     * @param list<FieldMetadata> $fields Available candidate fields.
     * @param PermissionContext $context Actor security context.
     * @return list<FieldMetadata> Permitted visible fields.
     */
    public function filterVisibleFieldsByProfile(
        string $moduleName,
        array $fields,
        PermissionContext $context
    ): array;
}
