<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Validator\Type\DateTimeUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\NumericUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\SecurityUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\SelectionUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\StructuredUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\TextualUiTypeValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Universal UiType Validation Facade.
 *
 * Coordinates specialized validators across all 46 system UiTypes using Yii3 Validator
 * and domain engines (Brick\Math, Symfony HTML Sanitizer, ext-sodium, and IANA timezones).
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class UiTypeValidator
{
    private NumericUiTypeValidator $numericValidator;
    private TextualUiTypeValidator $textualValidator;
    private DateTimeUiTypeValidator $dateTimeValidator;
    private SelectionUiTypeValidator $selectionValidator;
    private StructuredUiTypeValidator $structuredValidator;
    private SecurityUiTypeValidator $securityValidator;

    /**
     * @param ValidatorInterface|null $validator Optional Yii3 validator instance.
     * @param PermissionGuard|null    $guard     Optional permission guard (security checks fail closed when null).
     */
    public function __construct(
        ?ValidatorInterface $validator = null,
        ?PermissionGuard $guard = null,
    ) {
        $v = $validator ?? new Validator();
        $this->numericValidator = new NumericUiTypeValidator($v);
        $this->textualValidator = new TextualUiTypeValidator($v);
        $this->dateTimeValidator = new DateTimeUiTypeValidator();
        $this->selectionValidator = new SelectionUiTypeValidator($v);
        $this->structuredValidator = new StructuredUiTypeValidator($v);
        $this->securityValidator = new SecurityUiTypeValidator($guard);
    }

    /**
     * Validates field value format against its UiType definition.
     *
     * @param FieldMetadata          $field    Field definition.
     * @param mixed                  $value    Non-empty value to validate.
     * @param int|null               $recordId Record ID being modified.
     * @param PermissionContext|null $context  Security permission context.
     * @return string|null Error message or null if valid.
     */
    public function validateUiType(
        FieldMetadata $field,
        mixed $value,
        ?int $recordId = null,
        ?PermissionContext $context = null
    ): ?string {
        return $this->securityValidator->validate($field, $value, $recordId, $context)
            ?? $this->numericValidator->validate($field, $value)
            ?? $this->textualValidator->validate($field, $value)
            ?? $this->dateTimeValidator->validate($field, $value)
            ?? $this->selectionValidator->validate($field, $value)
            ?? $this->structuredValidator->validate($field, $value);
    }
}
