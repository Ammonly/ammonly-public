<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for saving or resetting authoritative module-level default view configurations
 * (`PUT /api/v1/system/modules/{tier}/{module}/view-defaults`).
 */
final readonly class SaveModuleViewDefaultsRequestDto
{
    public const array ALLOWED_SCOPES = [
        'surface', 'datagrid', 'cards', 'collection', 'all',
    ];

    /**
     * @param array<string, mixed>|null $preferences
     */
    public function __construct(
        #[Data('scope')]
        #[In(self::ALLOWED_SCOPES, message: 'Invalid module view defaults scope.')]
        public string $scope = 'surface',
        #[Data('view_slug')]
        #[Regex('/^[a-z0-9_-]{1,64}$/', skipOnEmpty: new WhenNull(), message: 'Invalid view_slug identifier.')]
        public ?string $viewSlug = null,
        #[Data('preferences')]
        #[Count(max: 80, skipOnEmpty: new WhenNull())]
        public ?array $preferences = null,
        #[Data('reset_scope')]
        public bool $resetScope = false,
        #[Data('clear_user_overrides')]
        public bool $clearUserOverrides = false,
    ) {
    }
}
