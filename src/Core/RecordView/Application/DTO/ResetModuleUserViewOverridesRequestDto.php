<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for clearing personal user view overrides of a module
 * (`DELETE /api/v1/system/modules/{tier}/{module}/user-view-overrides`).
 */
final readonly class ResetModuleUserViewOverridesRequestDto
{
    public const array ALLOWED_SCOPES = [
        'all', 'surface', 'fields', 'relations', 'datagrid', 'cards', 'collection',
    ];

    public function __construct(
        #[Data('scope')]
        #[In(self::ALLOWED_SCOPES, message: 'Invalid user view overrides reset scope.')]
        public string $scope = 'all',
        #[Data('view_slug')]
        #[Regex('/^[a-z0-9_-]{1,64}$/', skipOnEmpty: new WhenNull(), message: 'Invalid view_slug identifier.')]
        public ?string $viewSlug = null,
    ) {
    }
}
