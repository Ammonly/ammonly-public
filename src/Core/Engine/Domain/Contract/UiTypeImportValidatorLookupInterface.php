<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure Domain lookup contract for resolving import validators by UiType machine `name`.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface UiTypeImportValidatorLookupInterface
{
    /**
     * Returns the registered import validator for a UiType machine name, or null if absent.
     */
    public function getImportValidator(string $uitypeName): ?UiTypeImportValueValidatorInterface;
}
