<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Data Transfer Object representing a single detected database schema drift item.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class SchemaDriftItemDto
{
    public const string OP_CREATE_TABLE = 'CREATE_TABLE';
    public const string OP_ADD_COLUMN = 'ADD_COLUMN';
    public const string OP_MODIFY_COLUMN = 'MODIFY_COLUMN';
    public const string OP_ADD_INDEX = 'ADD_INDEX';
    public const string OP_ADD_CONSTRAINT = 'ADD_CONSTRAINT';
    public const string OP_DROP_CONSTRAINT = 'DROP_CONSTRAINT';

    public const string STATUS_PENDING = 'PENDING';
    public const string STATUS_APPLIED = 'APPLIED';
    public const string STATUS_FAILED = 'FAILED';

    /**
     * SchemaDriftItemDto constructor.
     *
     * @param string $operation Drift operation type (CREATE_TABLE, ADD_COLUMN, MODIFY_COLUMN, ADD_INDEX).
     * @param string $tableName Target database table name.
     * @param string $targetName Target element identifier (table, column, or index name).
     * @param string $expectedDefinition Canonical expected definition from base SQL files.
     * @param string|null $actualDefinition Actual definition inspected in live database (null if missing).
     * @param string $fixSql Idempotent DDL statement to heal the detected drift.
     * @param string $status Execution status (PENDING, APPLIED, FAILED).
     * @param string|null $errorMessage Optional error description if applying the fix failed.
     */
    public function __construct(
        public string $operation,
        public string $tableName,
        public string $targetName,
        public string $expectedDefinition,
        public ?string $actualDefinition,
        public string $fixSql,
        public string $status = self::STATUS_PENDING,
        public ?string $errorMessage = null
    ) {
    }

    /**
     * Returns a copy of this drift item with updated execution status.
     */
    public function withStatus(string $status, ?string $errorMessage = null): self
    {
        return new self(
            operation: $this->operation,
            tableName: $this->tableName,
            targetName: $this->targetName,
            expectedDefinition: $this->expectedDefinition,
            actualDefinition: $this->actualDefinition,
            fixSql: $this->fixSql,
            status: $status,
            errorMessage: $errorMessage
        );
    }

    /**
     * Exports the drift item to an associative array for CLI or API reporting.
     *
     * @return array{
     *     operation: string,
     *     table_name: string,
     *     target_name: string,
     *     expected_definition: string,
     *     actual_definition: ?string,
     *     fix_sql: string,
     *     status: string,
     *     error_message: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'table_name' => $this->tableName,
            'target_name' => $this->targetName,
            'expected_definition' => $this->expectedDefinition,
            'actual_definition' => $this->actualDefinition,
            'fix_sql' => $this->fixSql,
            'status' => $this->status,
            'error_message' => $this->errorMessage,
        ];
    }
}
