<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Navigation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;

/**
 * Value object encapsulating navigation query scope and metadata.
 *
 * @internal
 * @package App\Core\Engine\Application\Navigation
 */
final readonly class NavigationScope
{
    /**
     * @param ModuleMetadata            $module         Module metadata.
     * @param array<int, FieldMetadata> $fields         Profile-visible field metadata list.
     * @param FilterMetadata            $filter         Filter metadata.
     * @param GridRequest               $request        Grid request.
     * @param PermissionContext         $context        Security context.
     * @param bool                      $applyOwner     Whether to apply owner scope.
     * @param string                    $contextHash    Unique query hash.
     * @param array<int, FieldMetadata> $securityFields Full unfiltered module fields for security predicates.
     */
    public function __construct(
        public ModuleMetadata    $module,
        public array             $fields,
        public FilterMetadata    $filter,
        public GridRequest       $request,
        public PermissionContext $context,
        public bool              $applyOwner,
        public string            $contextHash,
        public array             $securityFields = [],
    ) {
    }
}
