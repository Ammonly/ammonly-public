<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object containing the metrics and error logs of an import operation.
 *
 * @package App\Core\DataExchange\Domain\Model
 */
final readonly class ImportResultDto
{
    public bool $success;
    public int $totalRows;
    public int $insertedRows;
    public int $importedRows;
    public int $updatedRows;
    public int $skippedRows;
    public int $errorRows;
    public int $failedRows;
    /** @var list<array{row: int, message: string}> */
    public array $errors;
    public bool $dryRun;
    public ?int $jobId;

    /**
     * ImportResultDto constructor.
     *
     * @param bool                                   $success      True if completed without fatal abort.
     * @param int                                    $totalRows    Total rows parsed from source file.
     * @param int                                    $importedRows Newly imported/inserted record count.
     * @param int                                    $updatedRows  Updated existing record count.
     * @param int                                    $skippedRows  Skipped duplicate or blank row count.
     * @param int                                    $failedRows   Rows rejected due to validation failure.
     * @param list<array{row: int, message: string}> $errors       Detailed row-level error log.
     */
    public function __construct(
        bool $success = true,
        int $totalRows = 0,
        int $importedRows = 0,
        int $updatedRows = 0,
        int $skippedRows = 0,
        int $failedRows = 0,
        array $errors = []
    ) {
        $this->success = $success;
        $this->totalRows = $totalRows;
        $this->importedRows = $importedRows;
        $this->insertedRows = $importedRows;
        $this->updatedRows = $updatedRows;
        $this->skippedRows = $skippedRows;
        $this->failedRows = $failedRows;
        $this->errorRows = $failedRows;
        $this->errors = $errors;
        $this->dryRun = false;
        $this->jobId = null;
    }

    /**
     * Serializes result object to an array.
     *
     * @return array{
     *     success: bool,
     *     total_rows: int,
     *     inserted_rows: int,
     *     imported_rows: int,
     *     updated_rows: int,
     *     skipped_rows: int,
     *     error_rows: int,
     *     failed_rows: int,
     *     errors_count: int,
     *     errors: list<array{row: int, message: string}>,
     *     dry_run: bool,
     *     job_id: int|null
     * }
     */
    public function toArray(): array
    {
        return [
            'success'       => $this->success,
            'total_rows'    => $this->totalRows,
            'inserted_rows' => $this->insertedRows,
            'imported_rows' => $this->importedRows,
            'updated_rows'  => $this->updatedRows,
            'skipped_rows'  => $this->skippedRows,
            'error_rows'    => $this->errorRows,
            'failed_rows'   => $this->failedRows,
            'errors_count'  => count($this->errors),
            'errors'        => $this->errors,
            'dry_run'       => $this->dryRun,
            'job_id'        => $this->jobId,
        ];
    }
}
