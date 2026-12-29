<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Validator\FieldDefinitionUiTypeValidator;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Service\FieldDefinitionUiTypeValidatorInterface;
use App\Core\Engine\Domain\Service\PhysicalFieldColumnSynchronizerInterface;
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use Exception;
use PDO;

/**
 * Service handling creation, CBAC authorization, validation, and atomic column synchronization for new module fields.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ModuleFieldCreationService
{
    private const string MODULE_SYSTEM_MODULES = 'system_modules';
    private const string ACTION_MANAGE_FIELDS = 'manage_fields';
    private const string TOOL_MODULE_BUILDER = 'module_builder';
    private const string ERR_INVALID_FIELD_KEY = 'Invalid field key format. Must match [a-zA-Z0-9_]{1,64}.';
    private const string ERR_COLUMN_SYNC_FAILED = 'Failed to synchronize physical database column for field.';

    private string $tablePrefix;
    private PermissionGuard $permissionGuard;
    private ModuleFieldRecordPersistenceHelper $persistenceHelper;
    private FieldDefinitionUiTypeValidatorInterface $uiTypeValidator;
    private PhysicalFieldColumnSynchronizerInterface $columnSynchronizer;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?FieldDefinitionUiTypeValidatorInterface $uiTypeValidator = null,
        ?PhysicalFieldColumnSynchronizerInterface $columnSynchronizer = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->persistenceHelper = new ModuleFieldRecordPersistenceHelper($this->pdo, $this->tablePrefix);
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            profileRepo: new SqlProfilePermissionRepository($this->pdo, tablePrefix: $this->tablePrefix)
        );
        $this->uiTypeValidator = $uiTypeValidator ?? new FieldDefinitionUiTypeValidator(
            $this->pdo,
            new InlinePicklistCreationService($this->pdo, $this->tablePrefix),
            $this->tablePrefix
        );
        $this->columnSynchronizer = $columnSynchronizer
            ?? new PhysicalFieldColumnSynchronizer($this->pdo, $this->tablePrefix, $this->permissionGuard);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{success: bool, error?: string, data?: array<string, mixed>}
     */
    public function create(int $moduleId, array $body, ?PermissionContext $context = null): array
    {
        $authorizedContext = $this->assertAuthorized($context);

        $label = trim((string) ($body['label'] ?? ''));
        $fieldKey = trim((string) ($body['field_key'] ?? ''));
        $uitypeId = (int) ($body['uitype_id'] ?? 0);

        $precheckError = $this->validateAndPrepareBody(
            $moduleId,
            $label,
            $uitypeId,
            $fieldKey,
            $body,
            $authorizedContext
        );
        if ($precheckError !== null) {
            return ['success' => false, 'error' => $precheckError];
        }

        $newId = $this->persistAndSynchronizeField($moduleId, $fieldKey, $label, $uitypeId, $body, $authorizedContext);
        if ($newId === null) {
            return ['success' => false, 'error' => self::ERR_COLUMN_SYNC_FAILED];
        }

        if (!empty($body['is_global_search'])) {
            (new SearchIndexOptimizer($this->pdo))->synchronizeFieldIndex($moduleId, $newId, $this->tablePrefix);
        }

        return [
            'success' => true,
            'data'    => ['id' => $newId, 'field_key' => $fieldKey, 'label' => $label, 'uitype_id' => $uitypeId],
        ];
    }

    /** Validates input payload for creating a module field, auto-generating field key if omitted. */
    public function validateCreatePayload(string $label, int $uitypeId, string $fieldKey, int $moduleId): ?string
    {
        if ($label === '' || $uitypeId <= 0) {
            return $label === '' ? 'Label is required.' : 'Valid UiType is required.';
        }

        $effectiveKey = $fieldKey !== '' ? $fieldKey : $this->generateFieldKeyFromLabel($label);
        if (!SqlIdentifierValidator::isValid($effectiveKey)) {
            return self::ERR_INVALID_FIELD_KEY;
        }

        return $this->fieldKeyExists($moduleId, $effectiveKey)
            ? sprintf('Field with key "%s" already exists in this module.', $effectiveKey)
            : null;
    }

    /** Checks if a field key already exists within the target module. */
    public function fieldKeyExists(int $moduleId, string $fieldKey): bool
    {
        return $this->persistenceHelper->fieldKeyExists($moduleId, $fieldKey);
    }

    private function assertAuthorized(?PermissionContext $context): PermissionContext
    {
        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }

        $allowed = $this->permissionGuard->canAction($context, self::ACTION_MANAGE_FIELDS, self::MODULE_SYSTEM_MODULES)
            || $this->permissionGuard->canTool($context, self::TOOL_MODULE_BUILDER);
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }

        return $context;
    }

    /** @param array<string, mixed> $body */
    private function validateAndPrepareBody(
        int $moduleId,
        string $label,
        int $uitypeId,
        string &$fieldKey,
        array &$body,
        PermissionContext $context
    ): ?string {
        if ($label === '' || $uitypeId <= 0) {
            return $label === '' ? 'Label is required.' : 'Valid UiType is required.';
        }

        if ($fieldKey === '') {
            $fieldKey = $this->generateFieldKeyFromLabel($label);
        }

        $validationError = $this->validateCreatePayload($label, $uitypeId, $fieldKey, $moduleId);
        if ($validationError !== null) {
            return $validationError;
        }

        $body['module_id'] = $moduleId;
        $body['label'] = $label;
        $body['field_key'] = $fieldKey;
        $body['uitype_id'] = $uitypeId;

        return $this->uiTypeValidator->validateAndEnrich($body, $body, $context);
    }

    private function generateFieldKeyFromLabel(string $label): string
    {
        $generated = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($label)), '_');

        return substr($generated !== '' ? $generated : 'field', 0, 64);
    }

    /** @param array<string, mixed> $body */
    private function persistAndSynchronizeField(
        int $moduleId,
        string $fieldKey,
        string $label,
        int $uitypeId,
        array &$body,
        PermissionContext $context
    ): ?int {
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        $newId = 0;

        try {
            $newId = $this->persistenceHelper->insertFieldRecord(
                $moduleId,
                $fieldKey,
                $label,
                $uitypeId,
                $body,
                $context
            );
            $body['id'] = $newId;
            if (!$this->synchronizePhysicalColumn($body, $context)) {
                $this->rollbackOrCleanupFieldRecord($startedTx, $moduleId, $newId);

                return null;
            }
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $newId;
        } catch (Exception $e) {
            $this->rollbackOrCleanupFieldRecord($startedTx, $moduleId, $newId);
            throw $e;
        }
    }

    /** @param array<string, mixed> $body */
    private function synchronizePhysicalColumn(array $body, PermissionContext $context): bool
    {
        if ($this->columnSynchronizer instanceof PhysicalFieldColumnSynchronizer) {
            return $this->columnSynchronizer->synchronizeColumn($body, $context);
        }

        return $this->columnSynchronizer->synchronizeColumn($body);
    }

    private function rollbackOrCleanupFieldRecord(bool $startedTx, int $moduleId, int $fieldId): void
    {
        $rolledBack = $startedTx && $this->pdo->inTransaction() && $this->pdo->rollBack();
        if ($fieldId > 0 && !$rolledBack) {
            $this->persistenceHelper->deleteFieldRecord($moduleId, $fieldId);
        }
    }
}
