<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\DuplicatePreviewRequestDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LiveDuplicateCheckService;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Generates per-row duplicate collision previews during tabular import analysis (`#622`).
 *
 * Evaluates initial uploaded rows against `LiveDuplicateCheckService` strictly inside the active tier,
 * enabling operators to pick `update`, `skip`, or `create` per colliding row before running the import.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final readonly class ImportDuplicatePreviewService
{
    private const int MAX_PREVIEW_ROWS = 25;

    private LiveDuplicateCheckService $liveService;
    private string $prefix;

    public function __construct(
        PDO $pdo,
        PermissionGuard $guard,
        ?string $tablePrefix = null,
        ?LiveDuplicateCheckService $liveService = null,
    ) {
        $this->prefix = TierPrefixResolver::explicitOrActive($tablePrefix);
        $this->liveService = $liveService ?? new LiveDuplicateCheckService($pdo, $guard, $this->prefix);
    }

    /**
     * @param array<int, array<string, string>> $sampleRows
     * @param array<string, string>             $suggestedMapping
     * @param list<FieldMetadata>               $importableFields
     * @return list<array<string, mixed>>
     */
    public function previewRowCollisions(
        string $moduleName,
        array $sampleRows,
        array $suggestedMapping,
        array $importableFields,
        PermissionContext $context,
    ): array {
        $candidateFields = $this->resolveCandidateFieldsByKey($importableFields);
        if ($candidateFields === [] || $sampleRows === []) {
            return [];
        }

        $isZeroIndexedList = array_is_list($sampleRows);
        $collisions = [];
        $rowsSlice = array_slice($sampleRows, 0, self::MAX_PREVIEW_ROWS, true);
        foreach ($rowsSlice as $idx => $fileRow) {
            $rowNumber = $isZeroIndexedList ? (((int) $idx) + 2) : (int) $idx;
            $mappedRow = self::mapSampleRow($fileRow, $suggestedMapping);
            $hit = $this->findFirstCollisionInRow($moduleName, $mappedRow, $candidateFields, $context);
            if ($hit !== null) {
                $collisions[] = ['row_number' => $rowNumber] + $hit;
            }
        }

        return $collisions;
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return array<string, FieldMetadata>
     */
    private function resolveCandidateFieldsByKey(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f->duplicateMode !== 'none' || $f->isUnique) {
                $out[$f->fieldKey] = $f;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $fileRow
     * @param array<string, string> $mapping
     * @return array<string, string>
     */
    private static function mapSampleRow(array $fileRow, array $mapping): array
    {
        $mapped = [];
        foreach ($mapping as $header => $fieldKey) {
            if ($fieldKey !== '' && isset($fileRow[$header])) {
                $val = trim((string) $fileRow[$header]);
                if ($val !== '') {
                    $mapped[$fieldKey] = $val;
                }
            }
        }

        return $mapped;
    }

    /**
     * @param array<string, string>        $mappedRow
     * @param array<string, FieldMetadata> $candidateFields
     * @return array<string, mixed>|null
     */
    private function findFirstCollisionInRow(
        string $moduleName,
        array $mappedRow,
        array $candidateFields,
        PermissionContext $context,
    ): ?array {
        foreach ($candidateFields as $fieldKey => $field) {
            $val = $mappedRow[$fieldKey] ?? '';
            if ($val === '') {
                continue;
            }
            $preview = $this->liveService->previewFieldDuplicates(
                $moduleName,
                new DuplicatePreviewRequestDto($fieldKey, $val, null, $mappedRow),
                $context,
                $this->prefix
            );
            $first = $preview['matches'][0] ?? null;
            if (is_array($first)) {
                return [
                    'field_key'      => $fieldKey,
                    'field_label'    => $field->label,
                    'incoming_value' => $val,
                    'existing_id'    => $first['id'] ?? null,
                    'existing_title' => $first['title'] ?? null,
                    'owner_name'     => $first['owner_name'] ?? null,
                    'match_reason'   => $first['match_reason'] ?? 'same_identifier',
                ];
            }
        }

        return null;
    }
}
