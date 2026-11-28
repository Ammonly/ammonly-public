<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Abstract Base Data Transfer Object for picklist values.
 *
 * Provides shared fields, Yii3 validation attributes, array hydration,
 * and dual snake_case/camelCase property compatibility.
 *
 * @package App\Core\Engine\Application\Dto
 */
abstract class AbstractPicklistValueDto
{
    public const array ALLOWED_STAGE_CATEGORIES = ['open', 'won', 'lost', 'cancelled', 'on_hold'];

    #[Required(message: 'Label is required.')]
    #[Length(min: 1, max: 128)]
    public string $label = '';

    #[Length(max: 128, skipOnEmpty: true)]
    public string $value = '';

    #[Data('short_code')]
    #[Length(max: 32, skipOnEmpty: true)]
    public ?string $shortCode = null;

    #[Length(max: 32, skipOnEmpty: true)]
    public ?string $color = null;

    #[Data('icon_class')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $iconClass = null;

    #[Data('is_default')]
    #[In([0, 1], strict: true)]
    public int $isDefault = 0;

    #[Data('is_editable')]
    #[In([0, 1], strict: true)]
    public int $isEditable = 1;

    #[Data('is_active')]
    #[In([0, 1], strict: true)]
    public int $isActive = 1;

    #[Data('stage_category')]
    #[In(self::ALLOWED_STAGE_CATEGORIES, strict: true, message: 'Invalid stage category.')]
    public string $stageCategory = 'open';

    #[Data('default_probability')]
    #[Integer(min: 0, max: 100, skipOnEmpty: true)]
    public ?int $defaultProbability = null;

    #[Data('sla_max_hours')]
    #[Integer(min: 1, max: 87600, skipOnEmpty: true)]
    public ?int $slaMaxHours = null;

    #[Data('requires_reason_picklist_id')]
    #[Integer(min: 1, skipOnEmpty: true)]
    public ?int $requiresReasonPicklistId = null;

    #[Data('stage_hint')]
    #[Length(max: 500, skipOnEmpty: true)]
    public ?string $stageHint = null;

    /**
     * Accepts variadic named parameters or array for flexible instantiation.
     *
     * @param mixed ...$params Variadic key-value arguments or single array payload.
     */
    public function __construct(mixed ...$params)
    {
        $payload = count($params) === 1 && isset($params[0]) && is_array($params[0])
            ? $params[0]
            : $params;

        if ($payload !== []) {
            $this->hydratePayload($payload);
        }
    }

    /** @param array<string|int, mixed> $payload */
    protected function hydratePayload(array $payload): void
    {
        if (isset($payload['label']) && is_string($payload['label'])) {
            $this->label = trim($payload['label']);
        }
        if (isset($payload['value']) && is_string($payload['value'])) {
            $this->value = trim($payload['value']);
        }

        $this->hydrateShortCodeAndColor($payload);
        $this->hydrateIconAndFlags($payload);
        $this->hydrateStageMetadata($payload);
    }

    public function isValidStageCategory(): bool
    {
        return in_array($this->stageCategory, self::ALLOWED_STAGE_CATEGORIES, true);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateStageMetadata(array $payload): void
    {
        $rawCat = $payload['stageCategory'] ?? $payload['stage_category'] ?? null;
        if (is_string($rawCat) && trim($rawCat) !== '') {
            $this->stageCategory = strtolower(trim($rawCat));
        }

        $this->defaultProbability = self::parseProbability(
            $payload['defaultProbability'] ?? $payload['default_probability'] ?? null
        );
        $this->slaMaxHours = self::parsePositiveInt($payload['slaMaxHours'] ?? $payload['sla_max_hours'] ?? null);
        $this->requiresReasonPicklistId = self::parsePositiveInt(
            $payload['requiresReasonPicklistId'] ?? $payload['requires_reason_picklist_id'] ?? null
        );
        $this->stageHint = self::parseStageHint($payload['stageHint'] ?? $payload['stage_hint'] ?? null);
    }

    private static function parseProbability(mixed $val): ?int
    {
        if ($val === null || $val === '' || !is_numeric($val)) {
            return null;
        }

        return max(0, min(100, (int) $val));
    }

    private static function parsePositiveInt(mixed $val): ?int
    {
        if ($val === null || $val === '' || !is_numeric($val) || (int) $val <= 0) {
            return null;
        }

        return (int) $val;
    }

    private static function parseStageHint(mixed $val): ?string
    {
        if (!is_string($val) || trim($val) === '') {
            return null;
        }

        return mb_substr(trim($val), 0, 500);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateShortCodeAndColor(array $payload): void
    {
        $rawCode = $payload['shortCode'] ?? $payload['short_code'] ?? null;
        if ($rawCode !== null && is_string($rawCode) && trim($rawCode) !== '') {
            $this->shortCode = trim($rawCode);
        }

        $rawColor = $payload['color'] ?? null;
        if ($rawColor !== null && is_string($rawColor) && trim($rawColor) !== '') {
            $this->color = trim($rawColor);
        }
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateIconAndFlags(array $payload): void
    {
        $rawIcon = $payload['iconClass'] ?? $payload['icon_class'] ?? null;
        if ($rawIcon !== null && is_string($rawIcon) && trim($rawIcon) !== '') {
            $this->iconClass = trim($rawIcon);
        }

        if (isset($payload['isDefault']) || isset($payload['is_default'])) {
            $this->isDefault = !empty($payload['isDefault'] ?? $payload['is_default']) ? 1 : 0;
        }
        if (isset($payload['isEditable']) || isset($payload['is_editable'])) {
            $this->isEditable = !empty($payload['isEditable'] ?? $payload['is_editable']) ? 1 : 0;
        }
        if (isset($payload['isActive']) || isset($payload['is_active'])) {
            $this->isActive = !empty($payload['isActive'] ?? $payload['is_active']) ? 1 : 0;
        }
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'short_code'                  => $this->shortCode,
            'icon_class'                  => $this->iconClass,
            'is_default'                  => $this->isDefault,
            'is_editable'                 => $this->isEditable,
            'is_active'                   => $this->isActive,
            'stage_category'              => $this->stageCategory,
            'default_probability'         => $this->defaultProbability,
            'sla_max_hours'               => $this->slaMaxHours,
            'requires_reason_picklist_id' => $this->requiresReasonPicklistId,
            'stage_hint'                  => $this->stageHint,
            default                       => null,
        };
    }

    public function __set(string $name, mixed $val): void
    {
        match ($name) {
            'short_code'                  => $this->shortCode = self::parseTrimmedNullable($val),
            'icon_class'                  => $this->iconClass = self::parseTrimmedNullable($val),
            'is_default'                  => $this->isDefault = !empty($val) ? 1 : 0,
            'is_editable'                 => $this->isEditable = !empty($val) ? 1 : 0,
            'is_active'                   => $this->isActive = !empty($val) ? 1 : 0,
            'stage_category'              => $this->stageCategory = is_string($val) && trim($val) !== ''
                ? strtolower(trim($val))
                : 'open',
            'default_probability'         => $this->defaultProbability = self::parseProbability($val),
            'sla_max_hours'               => $this->slaMaxHours = self::parsePositiveInt($val),
            'requires_reason_picklist_id' => $this->requiresReasonPicklistId = self::parsePositiveInt($val),
            'stage_hint'                  => $this->stageHint = self::parseStageHint($val),
            default                       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'short_code', 'icon_class', 'is_default', 'is_editable', 'is_active',
            'stage_category', 'default_probability', 'sla_max_hours', 'requires_reason_picklist_id', 'stage_hint',
            'shortCode', 'iconClass', 'isDefault', 'isEditable', 'isActive',
            'stageCategory', 'defaultProbability', 'slaMaxHours', 'requiresReasonPicklistId', 'stageHint',
        ], true);
    }

    private static function parseTrimmedNullable(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
