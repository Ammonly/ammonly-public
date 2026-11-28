<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/system/module-builder/suggest-field`.
 *
 * @package App\Core\ModuleBuilder\Application\Dto
 */
final readonly class SuggestFieldRequestDto
{
    public function __construct(
        #[Trim]
        #[Required(message: 'Field label is required for suggestion.')]
        #[Length(min: 1, max: 120, lessThanMinMessage: 'Field label is required for suggestion.')]
        public string $label = '',
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z0-9_]+$/i', skipOnEmpty: true, message: 'Invalid uitype identifier.')]
        public string $uitype = '',
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z0-9_]+$/i', skipOnEmpty: true, message: 'Invalid uitype_name identifier.')]
        public string $uitypeName = '',
        #[Trim]
        #[Length(min: 1, max: 32, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z][a-z0-9_]*$/i', skipOnEmpty: true, message: 'Invalid table_alias identifier.')]
        public string $tableAlias = 't',
    ) {
    }

    public function resolvedUitype(): ?string
    {
        $resolved = $this->uitype !== '' ? $this->uitype : $this->uitypeName;

        return $resolved !== '' ? $resolved : null;
    }

    public function resolvedTableAlias(): string
    {
        return $this->tableAlias !== '' ? $this->tableAlias : 't';
    }
}
