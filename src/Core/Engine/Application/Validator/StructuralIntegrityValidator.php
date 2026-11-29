<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Contract\HierarchyCycleValidatorInterface;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Validates structural integrity rules: hierarchy cycles, owner assignments, and unique constraints.
 *
 * @package App\Core\Engine\Application\Validator
 */
final readonly class StructuralIntegrityValidator
{
    /**
     * StructuralIntegrityValidator constructor.
     *
     * @param PDO                              $pdo                Database connection.
     * @param HierarchyCycleValidatorInterface $cycleValidator     Hierarchy cycle validator.
     * @param TierPrefixResolverInterface|null $tierPrefixResolver Optional tier prefix resolver.
     * @param string|null                      $tablePrefix        Optional explicit active tier table prefix.
     */
    public function __construct(
        private PDO $pdo,
        private HierarchyCycleValidatorInterface $cycleValidator,
        private ?TierPrefixResolverInterface $tierPrefixResolver = null,
        private ?string $tablePrefix = null,
    ) {
    }

    /**
     * Validates hierarchy cycle, uniqueness integrity, and structure assignment rules.
     *
     * @param FieldMetadata        $field    Field definition.
     * @param mixed                $value    The input value to validate.
     * @param array<string, mixed> $data     Full payload data.
     * @param string               $table    Target database table.
     * @param int|null             $recordId Record ID for update checks.
     * @return string|null Error message or null if valid.
     */
    public function validateStructuralIntegrity(
        FieldMetadata $field,
        mixed         $value,
        array         $data,
        string        $table,
        ?int          $recordId
    ): ?string {
        $cycleError = $this->validateHierarchyCycle($field, $value, $table, $recordId);
        if ($cycleError !== null) {
            return $cycleError;
        }

        $ownerError = $this->validateOwnerAssignment($field, $value, $data, $table);
        if ($ownerError !== null) {
            return $ownerError;
        }

        return $field->isUnique ? $this->checkUnique($field, $value, $table, $recordId) : null;
    }

    /**
     * Validates that setting parent_id does not create a hierarchy cycle.
     */
    private function validateHierarchyCycle(
        FieldMetadata $field,
        mixed         $value,
        string        $table,
        ?int          $recordId
    ): ?string {
        if ($field->fieldKey === 'parent_id' && is_numeric($value) && $table !== '') {
            $safeTable = SqlIdentifierValidator::assertIdentifier($table, 'table');
            try {
                $this->cycleValidator->validateNoCycle($safeTable, $recordId, (int) $value);
            } catch (ValidationException $e) {
                return $e->getMessage();
            }
        }

        return null;
    }

    /**
     * Validates that owner assignment to a structure has active users assigned in the active tier.
     *
     * @param FieldMetadata        $field Field definition.
     * @param mixed                $value Value to test.
     * @param array<string, mixed> $data  Full payload data.
     * @param string               $table Target database table.
     * @return string|null Error message or null.
     */
    private function validateOwnerAssignment(FieldMetadata $field, mixed $value, array $data, string $table): ?string
    {
        if ($field->fieldKey !== 'owner') {
            return null;
        }

        $ownerType = is_scalar($data['owner_type'] ?? null) ? (string) $data['owner_type'] : 'user';
        if ($ownerType !== 'structure' || !is_numeric($value)) {
            return null;
        }

        $relTable = SqlIdentifierValidator::quote($this->resolveActivePrefix($table) . 'rel_users_structure');
        $count = 0;
        try {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$relTable} WHERE `structure_id` = :sid");
            $stmt->execute([':sid' => (int) $value]);
            $count = (int) $stmt->fetchColumn();
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $count === 0
            ? sprintf(
                'Cannot assign "%s" to an organizational unit that has no active users.',
                $field->label
            )
            : null;
    }

    private function resolveActivePrefix(string $table): string
    {
        if ($this->tablePrefix !== null && $this->tablePrefix !== '') {
            return $this->tablePrefix;
        }

        $resolver = $this->tierPrefixResolver ?? new TierPrefixResolver();
        $extracted = TierRegistry::extractTablePrefix($table);
        if ($extracted !== null) {
            return $resolver->resolvePrefix($extracted);
        }

        return $resolver->resolvePrefix();
    }

    /**
     * Checks whether a field value already exists in the table (unique constraint).
     */
    private function checkUnique(
        FieldMetadata $field,
        mixed         $value,
        string        $table,
        ?int          $recordId
    ): ?string {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedColumn = SqlIdentifierValidator::quote($field->fieldKey);
        $sql = sprintf('SELECT COUNT(*) FROM %s WHERE %s = :value', $quotedTable, $quotedColumn);
        $params = [':value' => $value];

        if ($recordId !== null) {
            $sql .= ' AND `id` != :id';
            $params[':id'] = $recordId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $count = (int) $stmt->fetchColumn();

        if ($count > 0) {
            return sprintf('Field "%s" value must be unique; this value already exists.', $field->label);
        }

        return null;
    }
}
