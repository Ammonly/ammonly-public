<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Data Transfer Object for translation listing query parameters.
 *
 * @package App\Core\Translation\Application\Dto
 */
final class TranslationListQueryDto
{
    #[Regex(
        pattern: TranslationSecurityValidator::CATEGORY_REGEX,
        message: 'Category must contain 1 to 64 alphanumeric or underscore characters.',
        skipOnEmpty: true
    )]
    public ?string $category = null;

    #[Length(
        max: 100,
        greaterThanMaxMessage: 'Search term cannot exceed 100 characters.',
        skipOnEmpty: true
    )]
    public ?string $search = null;

    #[Regex(pattern: '/^(all|translated|missing)$/i', message: 'Invalid status filter.')]
    public string $status = 'all';

    #[Integer(min: 1, lessThanMinMessage: 'Page must be an integer greater than or equal to 1.')]
    public int $page = 1;

    #[Integer(
        min: 10,
        max: 200,
        lessThanMinMessage: 'Limit must be at least 10.',
        greaterThanMaxMessage: 'Limit cannot exceed 200.'
    )]
    public int $limit = 50;

    #[Regex(
        pattern: '/^(category|name|key|message_key|default_message|en|original|translation|target)$/i',
        message: 'Invalid sort field.'
    )]
    public string $sort = 'category';

    #[Regex(pattern: '/^(ASC|DESC)$/i', message: 'Sort direction must be ASC or DESC.')]
    public string $dir = 'ASC';

    public function __get(string $name): mixed
    {
        return match ($name) {
            'q'          => $this->search,
            'per_page'   => $this->limit,
            'sort_by'    => $this->sort,
            'sort_order' => $this->dir,
            default      => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'q'          => $this->search = (string) $value,
            'per_page'   => $this->limit = (int) $value,
            'sort_by'    => $this->sort = (string) $value,
            'sort_order' => $this->dir = (string) $value,
            default      => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['q', 'per_page', 'sort_by', 'sort_order'], true);
    }
}
