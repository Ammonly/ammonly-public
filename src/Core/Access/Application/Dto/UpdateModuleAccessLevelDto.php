<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/access/module-level`.
 *
 * @package App\Core\Access\Application\Dto
 */
final readonly class UpdateModuleAccessLevelDto
{
    public const array ALLOWED_LEVELS = ['public_read', 'public_edit', 'public_delete', 'private'];
    public const array ALLOWED_SCOPES = ['panel', 'helpdesk', 'crm', 'shop', 'admin', 'user', '1', '2', '3', '4'];

    public function __construct(
        #[Data('module_name')]
        #[Trim]
        #[Required(message: 'Field module_name is required.')]
        #[Regex(pattern: '/^[\w.-]{1,64}$/', message: 'Field module_name must be a valid module identifier.')]
        public string $moduleName = '',
        #[Data('access_level')]
        #[Trim]
        #[Required(message: 'Field access_level is required.')]
        #[In(self::ALLOWED_LEVELS, message: 'Field access_level must be a valid access level.')]
        public string $accessLevel = '',
        #[Trim]
        #[In(self::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $scope = null,
        #[Trim]
        #[In(self::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[In(self::ALLOWED_SCOPES, skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    public function resolveRequestedScope(): ?string
    {
        foreach ([$this->tier, $this->level, $this->scope] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }
}
