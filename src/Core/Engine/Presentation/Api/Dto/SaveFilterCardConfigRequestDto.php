<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\CardViewConfig;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/filters/{filterId}/cards`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class SaveFilterCardConfigRequestDto
{
    /**
     * @param list<mixed>|null $titleFields
     * @param list<mixed>|null $bodyFields
     */
    public function __construct(
        #[Data('avatar_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $avatarField = null,
        #[Data('title_fields')]
        public ?array $titleFields = null,
        #[Data('subtitle_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $subtitleField = null,
        #[Data('badge_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $badgeField = null,
        #[Data('body_fields')]
        public ?array $bodyFields = null,
        #[Trim]
        #[In(CardViewConfig::ALLOWED_DENSITIES, skipOnEmpty: true)]
        public ?string $density = null,
        #[Data('show_labels')]
        public ?bool $showLabels = null,
        #[Data('hide_empty')]
        public ?bool $hideEmpty = null,
        #[Data('show_quick_actions')]
        public ?bool $showQuickActions = null,
        #[Data('letter_field')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $letterField = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toRawConfigArray(): array
    {
        return [
            'avatar_field'       => $this->avatarField,
            'title_fields'       => $this->titleFields ?? [],
            'subtitle_field'     => $this->subtitleField,
            'badge_field'        => $this->badgeField,
            'body_fields'        => $this->bodyFields ?? [],
            'density'            => $this->density ?? CardViewConfig::DENSITY_STANDARD,
            'show_labels'        => $this->showLabels ?? false,
            'hide_empty'         => $this->hideEmpty ?? true,
            'show_quick_actions' => $this->showQuickActions ?? true,
        ];
    }
}
