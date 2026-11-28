<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for updating module field form presentation display mode.
 *
 * Validates display mode using Yii3 Validator attributes.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class UpdateFieldDisplayModeDto
{
    private const array ALLOWED_MODES = [
        FieldMetadata::DISPLAY_MODE_ICON_LABEL_VALUE,
        FieldMetadata::DISPLAY_MODE_VALUE_ONLY,
        FieldMetadata::DISPLAY_MODE_LABEL_VALUE,
        FieldMetadata::DISPLAY_MODE_STACKED_CARD,
    ];

    #[Required(message: 'Invalid display mode.')]
    #[In(self::ALLOWED_MODES, message: 'Invalid display mode.')]
    public string $displayMode;

    public ?string $formDisplayMode;

    /**
     * UpdateFieldDisplayModeDto constructor.
     *
     * @param string      $displayMode      Display mode identifier.
     * @param string|null $formDisplayMode  Fallback display mode key.
     * @param string      $display_mode     Alternative snake_case property for API hydration.
     * @param string|null $form_display_mode Alternative snake_case property for API hydration.
     */
    public function __construct(
        string $displayMode = '',
        ?string $formDisplayMode = null,
        #[Data('display_mode')] string $display_mode = '',
        #[Data('form_display_mode')] ?string $form_display_mode = null
    ) {
        $effDisplay = $displayMode !== '' ? $displayMode : $display_mode;
        $effForm = $formDisplayMode ?? $form_display_mode;
        $this->displayMode = $effDisplay !== '' ? $effDisplay : (string) $effForm;
        $this->formDisplayMode = $effForm;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'display_mode' => $this->displayMode,
            'form_display_mode' => $this->formDisplayMode,
            default => null,
        };
    }

    /**
     * Resolves the effective display mode string.
     *
     * @return string Sanitized and validated display mode.
     */
    public function getResolvedMode(): string
    {
        return $this->displayMode;
    }
}
