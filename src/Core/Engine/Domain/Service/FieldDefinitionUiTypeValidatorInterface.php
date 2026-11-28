<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Interface for validating and enriching module field definitions based on UiType.
 */
interface FieldDefinitionUiTypeValidatorInterface
{
    /**
     * Validates and enriches field definition payload based on UiType metadata.
     *
     * @param array<string, mixed> $data Data to be validated and enriched in place.
     * @param array<string, mixed> $input Raw input data from request.
     * @param PermissionContext|null $context User permission context.
     * @return string|null Error message or null on success.
     */
    public function validateAndEnrich(
        array &$data,
        array $input,
        ?PermissionContext $context = null
    ): ?string;
}
