<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemRecordRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use PDO;

/**
 * Persists imported `#72 cost_invoices` drafts, their line items, and verified extraction/deduplication metadata.
 */
final readonly class SqlCostInvoiceImportPersistenceRepository
{
    private const array VERIFIED_META_COLUMNS = [
        'acquisition_source',
        'ksef_subject_role',
        'source_scan_document_id',
        'source_file_sha256',
        'dedup_business_key',
        'potential_duplicate_of_id',
        'extraction_method',
        'extraction_metadata_json',
        'xml_sha256_hex',
        'fa3_xml',
        'parsed_parties_json',
        'parsed_lines_json',
        'supplier_id',
        'supplier_bank_account_id',
        'seller_iban',
        'received_at',
    ];

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        private ?PrefixGeneratorService $prefixGenerator = null,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    /**
     * Inserts a new purchase invoice draft and its line items inside the active database transaction.
     *
     * @param array<string, mixed>      $payload
     * @param array<int, FieldMetadata> $moduleFields
     * @return array{id: int, internal_number: string}
     */
    public function insertImportedDraft(
        array $payload,
        int $actorUserId,
        ?ModuleMetadata $module = null,
        array $moduleFields = [],
    ): array {
        $table = $this->prefix . 'mod_cost_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $actor = max(1, $actorUserId);

        $internalNo = $this->allocateInternalNumber($payload, $module, $moduleFields);
        $lines = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        unset($payload['items']);

        $rowValues = array_merge($payload, [
            'internal_number' => $internalNo,
            'received_at' => $payload['received_at'] ?? (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'created_by' => $actor,
            'owner' => $actor,
            'special_access' => 1,
        ]);

        $filtered = $liveCols !== [] ? array_intersect_key($rowValues, $liveCols) : $rowValues;
        $cols = [];
        $phs = [];
        $params = [];
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $phs[] = ":{$col}";
            $params[":{$col}"] = $val;
        }

        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $phs));
        $this->pdo->prepare($sql)->execute($params);
        $recordId = (int) $this->pdo->lastInsertId();

        if ($recordId > 0 && $lines !== []) {
            $lineTable = $this->prefix . 'mod_cost_invoices_line_items';
            if (SqlTableSchemaHelper::getTableColumns($this->pdo, $lineTable) !== []) {
                (new SqlLineItemRecordRepository($this->pdo))->saveItems($lineTable, $recordId, $lines, $actor);
            }
        }

        return ['id' => $recordId, 'internal_number' => $internalNo];
    }

    /**
     * Applies server-verified import/extraction metadata after AI proposal confirmation via Universal CRUD.
     *
     * @param array<string, mixed> $verifiedMeta
     */
    public function applyVerifiedImportMetadata(int $costInvoiceId, array $verifiedMeta): void
    {
        if ($costInvoiceId <= 0 || $verifiedMeta === []) {
            return;
        }
        $table = $this->prefix . 'mod_cost_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return;
        }

        $allowed = array_flip(self::VERIFIED_META_COLUMNS);
        $sets = [];
        $params = [':_id' => $costInvoiceId];
        foreach ($verifiedMeta as $col => $val) {
            if (!isset($allowed[$col], $liveCols[$col]) || $val === null || $val === '') {
                continue;
            }
            SqlIdentifierValidator::assertIdentifier($col);
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        if ($sets === []) {
            return;
        }

        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :_id', $table, implode(', ', $sets));
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed>      $payload
     * @param array<int, FieldMetadata> $moduleFields
     */
    private function allocateInternalNumber(
        array $payload,
        ?ModuleMetadata $module,
        array $moduleFields,
    ): string {
        $existing = trim((string) ($payload['internal_number'] ?? ''));
        if ($existing !== '' && $existing !== '[auto]') {
            return $existing;
        }
        if ($this->prefixGenerator !== null && $module !== null) {
            $generated = $this->prefixGenerator->generateForCreate($module, $moduleFields, $payload);
            $candidate = trim((string) ($generated['internal_number'] ?? ''));
            if ($candidate !== '' && $candidate !== '[auto]') {
                return $candidate;
            }
        }

        return sprintf('CINV/%s/%s', date('Y'), strtoupper(bin2hex(random_bytes(3))));
    }
}
