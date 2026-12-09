<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Settings\Domain\Service\SettingConstraintCatalog;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Settings\Domain\Service\SettingValueValidator;

/**
 * Enforces `settings_parameters` (`#8`) catalog immutability and value validation on Universal CRUD mutations.
 *
 * Prevents bypassing `SettingsApiController` / `SettingsCatalogApplicationService` via
 * `/api/v1/engine/settings_parameters` to overwrite `is_readonly` rows or protected security keys.
 */
final readonly class SettingsParametersCrudLifecycleHook implements RecordLifecycleHookInterface
{
    public function __construct(
        private SettingValueValidator $validator = new SettingValueValidator(),
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return $moduleName === 'settings_parameters'
            && in_array($phase, ['before_create', 'before_update', 'before_delete'], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        return match ($context->phase) {
            'before_create' => $this->guardCreate($context->payload),
            'before_update' => $this->guardUpdate($context->payload, $context->snapshot ?? []),
            'before_delete' => $this->guardDelete($context->snapshot ?? []),
            default         => $context->payload,
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function guardCreate(array $payload): array
    {
        $key = trim((string) ($payload['setting_key'] ?? ''));
        if ($key === '' || SettingValueValidator::isProtectedSecurityKey($key)) {
            throw new ValidationException([
                'setting_key' => 'Protected or empty security parameter keys cannot be created via CRUD.',
            ]);
        }

        return $this->validateAndNormalizeValue($key, $payload, SettingConstraintCatalog::TYPE_STRING, false);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function guardUpdate(array $payload, array $snapshot): array
    {
        $existingKey = trim((string) ($snapshot['setting_key'] ?? $payload['setting_key'] ?? ''));
        $isReadonly = ((int) ($snapshot['is_readonly'] ?? 0)) === 1
            || SettingValueValidator::isProtectedSecurityKey($existingKey);
        if ($isReadonly) {
            throw new ValidationException([
                'setting_key' => 'Read-only or security-protected system parameter cannot be modified.',
            ]);
        }
        if (
            array_key_exists('setting_key', $payload)
            && trim((string) $payload['setting_key']) !== $existingKey
        ) {
            throw new ValidationException([
                'setting_key' => 'Renaming an existing system parameter key is forbidden.',
            ]);
        }
        if (
            array_key_exists('special_access', $payload)
            && ((int) ($snapshot['is_system'] ?? 0)) === 1
            && (int) $payload['special_access'] !== 1
        ) {
            throw new ValidationException([
                'special_access' => 'Built-in system parameters cannot be archived, hidden, or deleted.',
            ]);
        }
        if (!array_key_exists('setting_value', $payload)) {
            return $payload;
        }
        $rawVal = (string) ($payload['setting_value'] ?? '');
        $isMaskedSecret = SettingsSecretMasker::isSecret($existingKey, $snapshot)
            && SettingsSecretMasker::isMaskPlaceholder($rawVal);
        if ($isMaskedSecret) {
            unset($payload['setting_value']);

            return $payload;
        }
        $valueType = (string) ($snapshot['value_type'] ?? SettingConstraintCatalog::TYPE_STRING);

        return $this->validateAndNormalizeValue($existingKey, $payload, $valueType, false);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function guardDelete(array $snapshot): array
    {
        $key = trim((string) ($snapshot['setting_key'] ?? ''));
        $protected = ((int) ($snapshot['is_system'] ?? 0)) === 1
            || ((int) ($snapshot['is_readonly'] ?? 0)) === 1
            || SettingValueValidator::isProtectedSecurityKey($key);
        if ($protected) {
            throw new ValidationException([
                'id' => 'Built-in or read-only system parameters cannot be deleted.',
            ]);
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function validateAndNormalizeValue(
        string $key,
        array $payload,
        string $valueType,
        bool $isReadonly,
    ): array {
        if (!array_key_exists('setting_value', $payload)) {
            return $payload;
        }
        $rawSettingValue = (string) ($payload['setting_value'] ?? '');
        $outcome = $this->validator->validate($key, $rawSettingValue, $valueType, $isReadonly);
        if (!$outcome->isValid) {
            throw new ValidationException([
                'setting_value' => $outcome->errorMessage !== '' ? $outcome->errorMessage : 'Invalid parameter value.',
            ]);
        }
        $payload['setting_value'] = $outcome->normalizedValue;

        return $payload;
    }
}
