<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Registry\BuiltInUiTypeDefinitions;
use App\Core\Engine\Application\Registry\UiTypeRegistry;
use App\Core\Engine\Application\Registry\UiTypeRegistryFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\UiTypeValueValidatorInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Universal UiType Validation Facade backed by `UiTypeRegistry`.
 *
 * Delegates validation of all 53 built-in system UiTypes and module-registered custom UiTypes
 * through the centralized `UiTypeRegistry`, falling back to the core composite validator for
 * legacy short aliases (e.g. `email`, `integer`, `date`).
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class UiTypeValidator
{
    private UiTypeRegistry $registry;
    private UiTypeValueValidatorInterface $fallbackCoreValidator;

    /**
     * @param ValidatorInterface|null $validator Optional Yii3 validator instance.
     * @param PermissionGuard|null    $guard     Optional permission guard (security checks fail closed when null).
     * @param UiTypeRegistry|null     $registry  Optional central UiType registry (defaults to built-in 53 catalog).
     */
    public function __construct(
        ?ValidatorInterface $validator = null,
        ?PermissionGuard $guard = null,
        ?UiTypeRegistry $registry = null,
    ) {
        $this->registry = $registry ?? UiTypeRegistryFactory::createDefault(null, $guard, $validator);
        $this->fallbackCoreValidator = BuiltInUiTypeDefinitions::createCoreValueValidator($validator, $guard);
    }

    /**
     * Validates field value format against its registered UiType definition.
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
        ?PermissionContext $context = null,
    ): ?string {
        $registeredValidator = $this->registry->get($field->uitypeName)?->validator();
        if ($registeredValidator !== null) {
            return $registeredValidator->validate($field, $value, $recordId, $context);
        }
        if (!BuiltInUiTypeDefinitions::isKnownBuiltInOrAlias($field->uitypeName)) {
            return sprintf(
                "Unknown or unregistered UiType '%s' (missing server-side validator).",
                $field->uitypeName
            );
        }

        return $this->fallbackCoreValidator->validate($field, $value, $recordId, $context);
    }
}
