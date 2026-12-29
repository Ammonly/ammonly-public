<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for clearing non-security optional storefront data scopes.
 *
 * @package App\Modules\Cms\Start\Settings\Application\DTO
 */
final class CmsPrivacyClearDto
{
    #[Required(message: 'Clear scope is required.')]
    #[Length(min: 1, max: 32, greaterThanMaxMessage: 'Clear scope exceeds maximum length.')]
    public string $scope = '';

    public function __construct(mixed $scope = '')
    {
        $this->scope = is_string($scope) ? strtolower(trim($scope)) : '';
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'scope') {
            $this->scope = is_string($value) ? strtolower(trim($value)) : '';
        }
    }
}
