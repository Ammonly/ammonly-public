<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for server-side CRUD value validation of a single UiType.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface UiTypeValueValidatorInterface
{
    /**
     * Validates a non-empty field value against the UiType contract.
     *
     * @param FieldMetadata          $field    Field metadata definition.
     * @param mixed                  $value    Incoming field value to validate.
     * @param int|null               $recordId Record ID being modified (null for create).
     * @param PermissionContext|null $context  Optional security permission context.
     * @return string|null Validation error message or null when valid.
     */
    public function validate(
        FieldMetadata $field,
        mixed $value,
        ?int $recordId = null,
        ?PermissionContext $context = null,
    ): ?string;
}
