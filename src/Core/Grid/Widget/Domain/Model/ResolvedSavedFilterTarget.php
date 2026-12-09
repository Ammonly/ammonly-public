<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * Immutable value object representing a validated saved filter, its owning module,
 * and the actor-readable fields resolved within the active tier.
 *
 * @package App\Core\Grid\Widget\Domain\Model
 */
final readonly class ResolvedSavedFilterTarget
{
    /**
     * @param ModuleMetadata       $module         Target module metadata.
     * @param FilterMetadata       $filter         Validated saved filter metadata.
     * @param list<FieldMetadata>  $readableFields Module fields readable by the active actor.
     * @param string               $tablePrefix    Validated SQL table prefix for the active tier.
     * @param list<FieldMetadata>  $allFields      Unfiltered module fields for security predicate enforcement.
     */
    public function __construct(
        public ModuleMetadata $module,
        public FilterMetadata $filter,
        public array $readableFields,
        public string $tablePrefix,
        public array $allFields = [],
    ) {
    }
}
