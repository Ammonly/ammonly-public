<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use Exception;

/**
 * Validates security, encrypted at-rest, QR generator, and superuser UiType field values.
 *
 * Handles: superuser_toggle (5004), encrypted_string (1030), qrcode (1020),
 * editor_fullscreen (1019), virtual_composite (1010).
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class SecurityUiTypeValidator
{
    public function __construct(
        private ?PermissionGuard $guard = null,
    ) {
    }
    /**
     * Validates security or cryptographic field value.
     *
     * @param FieldMetadata          $field    Field definition.
     * @param mixed                  $value    Value to validate.
     * @param int|null               $recordId Record ID being modified.
     * @param PermissionContext|null $context  Security permission context.
     * @return string|null Error message or null if valid.
     */
    public function validate(
        FieldMetadata $field,
        mixed $value,
        ?int $recordId = null,
        ?PermissionContext $context = null
    ): ?string {
        if (
            in_array($field->uitypeName, ['superuser_toggle', '5004'], true)
            || $field->fieldKey === 'is_superuser'
        ) {
            return $this->validateSuperuser($field, $value, $recordId, $context);
        }

        return match ($field->uitypeName) {
            'encrypted_string', 'encrypted', '1030'             => $this->validateEncrypted($field, $value),
            'qrcode', 'qr_code', '1020'                         => $this->validateQrCode($field, $value),
            'editor_fullscreen', 'zen_editor', 'wysiwyg', '1019' => $this->validateEditor($field, $value),
            'virtual_composite', '1010',
            'virtual_relation_omnibox', '7011'                  => $this->validateVirtualComposite($field),
            default => null,
        };
    }

    private function validateSuperuser(
        FieldMetadata $field,
        mixed $value,
        ?int $recordId,
        ?PermissionContext $context
    ): ?string {
        if (!in_array($value, [0, 1, '0', '1', true, false, 'true', 'false', '', null], true)) {
            return sprintf('Field "%s" must be a boolean value.', $field->label);
        }

        if ($context === null) {
            return null;
        }

        return $this->validateSuperuserModification($field, $value, $recordId, $context);
    }

    private function validateSuperuserModification(
        FieldMetadata $field,
        mixed $value,
        ?int $recordId,
        PermissionContext $context
    ): ?string {
        if ($this->guard === null || !$this->guard->canField($context, 'system_users', $field->fieldKey, 'write')) {
            return sprintf('Only a superuser can modify the "%s" field.', $field->label);
        }

        $isFalsy = in_array($value, [0, '0', false, 'false', '', null], true);
        $isTargetSelf = $recordId !== null
            && ($recordId === $context->actorUserId || $recordId === $context->realUserId);

        if ($isFalsy && $isTargetSelf) {
            return 'You cannot revoke your own Superuser privileges. Another superuser must perform this action.';
        }

        return null;
    }

    private function validateEncrypted(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = (string) $value;
        $trimmed = trim($stringVal);
        if (str_starts_with($stringVal, '••••')) {
            return null;
        }
        if (FieldEncryptionService::isEncrypted($trimmed) || str_starts_with(strtolower($trimmed), 'enc:v')) {
            return sprintf('Field "%s" cannot accept raw ciphertext envelopes.', $field->label);
        }

        $error = null;
        try {
            FieldEncryptionService::encryptPlaintext(
                $stringVal, null, FieldEncryptionService::buildFieldAad($field->moduleId, $field->fieldKey)
            );
        } catch (Exception) {
            $error = sprintf('Field "%s" failed cryptographic field encryption validation.', $field->label);
        }

        return $error;
    }

    private function validateQrCode(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = trim((string) $value);
        if (strlen($stringVal) > 2048) {
            return sprintf('Field "%s" payload exceeds maximum QR Code capacity (2,048 chars).', $field->label);
        }

        return null;
    }

    private function validateEditor(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = (string) $value;
        try {
            HtmlSanitizerService::sanitizeRichText($stringVal);
        } catch (Exception) {
            return sprintf('Field "%s" contains malformed or dangerous HTML markup.', $field->label);
        }

        return null;
    }

    private function validateVirtualComposite(FieldMetadata $field): string
    {
        return sprintf(
            'Field "%s" is a virtual calculated field and cannot be manually modified.',
            $field->label
        );
    }
}
