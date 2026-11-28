<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /htmx/engine/tickets/{id}/publish-kb`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class PublishKbFromTicketDto
{
    private const array ALLOWED_VISIBILITY_SCOPES = ['public_helpdesk', 'internal_crm', 'public', 'internal'];
    private const array ALLOWED_ARTICLE_STATUSES = ['published', 'draft'];
    private const array BOOLEAN_FLAG_VALUES = [0, 1, '0', '1', true, false, ''];

    public function __construct(
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $title = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $category = null,
        #[Data('visibility_scope')]
        #[In(self::ALLOWED_VISIBILITY_SCOPES, strict: true, skipOnEmpty: true)]
        public ?string $visibilityScope = null,
        #[Data('article_status')]
        #[In(self::ALLOWED_ARTICLE_STATUSES, strict: true, skipOnEmpty: true)]
        public ?string $articleStatus = null,
        #[Data('language_code')]
        #[Regex('/^[a-zA-Z]{2}(?:[_-][a-zA-Z]{2})?$/', skipOnEmpty: true)]
        public ?string $languageCode = null,
        #[Data('symptom_description')]
        #[Length(max: 65535, skipOnEmpty: true)]
        public ?string $symptomDescription = null,
        #[Data('solution_content')]
        #[Length(max: 65535, skipOnEmpty: true)]
        public ?string $solutionContent = null,
        #[Data('internal_notes')]
        #[Length(max: 65535, skipOnEmpty: true)]
        public ?string $internalNotes = null,
        #[Data('is_sync_enabled')]
        #[In(self::BOOLEAN_FLAG_VALUES, strict: true, skipOnEmpty: new WhenNull())]
        public int|string|bool|null $isSyncEnabled = null,
    ) {
    }

    /**
     * Converts populated DTO properties into the override map expected by `KnowledgeBaseTicketPublisherService`.
     *
     * @return array<string, mixed>
     */
    public function toOverridesArray(): array
    {
        $fields = [
            'title'               => $this->title,
            'category'            => $this->category,
            'visibility_scope'    => $this->visibilityScope,
            'article_status'      => $this->articleStatus,
            'language_code'       => $this->languageCode,
            'symptom_description' => $this->symptomDescription,
            'solution_content'    => $this->solutionContent,
            'internal_notes'      => $this->internalNotes,
        ];
        $overrides = array_filter($fields, static fn(?string $val): bool => $val !== null && $val !== '');
        if ($this->isSyncEnabled !== null && $this->isSyncEnabled !== '') {
            $overrides['is_sync_enabled'] = (int) (bool) (is_string($this->isSyncEnabled)
                ? (int) $this->isSyncEnabled
                : $this->isSyncEnabled);
        }

        return $overrides;
    }
}
