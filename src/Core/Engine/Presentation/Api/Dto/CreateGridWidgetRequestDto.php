<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/engine/widgets/create`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class CreateGridWidgetRequestDto
{
    private const string MODULE_IDENTIFIER_REGEX = '/^[a-zA-Z0-9_.-]+$/D';

    /**
     * @param array<string, mixed>|null $widgetParams
     */
    public function __construct(
        #[Data('target_module')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(self::MODULE_IDENTIFIER_REGEX, skipOnEmpty: true)]
        public ?string $targetModule = null,
        #[Data('widget_type')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_-]+$/D', skipOnEmpty: true)]
        public ?string $widgetType = null,
        #[Data('catalog_widget_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $catalogWidgetId = null,
        #[Trim]
        #[Length(max: 120, skipOnEmpty: true)]
        public ?string $label = null,
        #[Trim]
        #[Length(max: 120, skipOnEmpty: true)]
        public ?string $title = null,
        #[Integer(min: 1, max: 12, skipOnEmpty: true)]
        public ?int $width = null,
        #[Integer(min: 1, max: 12, skipOnEmpty: true)]
        public ?int $height = null,
        #[Data('tile_width')]
        #[Integer(min: 1, max: 12, skipOnEmpty: true)]
        public ?int $tileWidth = null,
        #[Data('tile_height')]
        #[Integer(min: 1, max: 12, skipOnEmpty: true)]
        public ?int $tileHeight = null,
        #[Data('source_module')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(self::MODULE_IDENTIFIER_REGEX, skipOnEmpty: true)]
        public ?string $sourceModule = null,
        #[Data('widget_params')]
        public ?array $widgetParams = null,
        #[Data('icon_class')]
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $iconClass = null,
        #[Data('tab_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $tabId = null,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(self::MODULE_IDENTIFIER_REGEX, skipOnEmpty: true)]
        public ?string $module = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayloadArray(): array
    {
        $map = [
            'target_module'     => $this->targetModule,
            'widget_type'       => $this->widgetType,
            'catalog_widget_id' => $this->catalogWidgetId,
            'label'             => $this->label,
            'title'             => $this->title,
            'width'             => $this->width,
            'height'            => $this->height,
            'tile_width'        => $this->tileWidth,
            'tile_height'       => $this->tileHeight,
            'source_module'     => $this->sourceModule,
            'widget_params'     => $this->widgetParams,
            'icon_class'        => $this->iconClass,
            'tab_id'            => $this->tabId,
            'module'            => $this->module,
            'tier'              => $this->tier,
            'level'             => $this->level,
        ];

        return array_filter($map, static fn(mixed $v): bool => $v !== null);
    }
}
