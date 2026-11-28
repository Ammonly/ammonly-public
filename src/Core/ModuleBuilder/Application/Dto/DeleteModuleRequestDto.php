<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for `DELETE /api/v1/system/module-builder/{id}`.
 *
 * @package App\Core\ModuleBuilder\Application\Dto
 */
final readonly class DeleteModuleRequestDto
{
    private const array ALLOWED_DROP_VALUES = ['0', '1', 'true', 'false', 0, 1, true, false, ''];

    public function __construct(
        #[In(self::ALLOWED_DROP_VALUES, strict: true, skipOnEmpty: true, message: 'Invalid drop_table flag.')]
        public string|int|bool|null $dropTable = null,
    ) {
    }

    public function shouldDropTable(): bool
    {
        return !in_array($this->dropTable, ['0', 'false', 0, false], true);
    }
}
