<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use PDO;

/**
 * Projects, formats, and BOLA-filters raw relation rows into uniform 360° summary descriptors.
 */
final readonly class Relation360RowProjector
{
    public const array TITLE_CANDIDATES = [
        'name',
        'subject',
        'title',
        'project_name',
        'stage_name',
        'task_name',
        'invoice_number',
        'quote_number',
        'order_number',
        'contract_number',
        'ticket_no',
        'full_name',
        'username',
    ];

    public const array STATUS_CANDIDATES = [
        'status',
        'stage',
        'ticket_status',
        'project_status',
        'stage_status',
        'task_status',
        'invoice_status',
        'proforma_status',
        'payment_status',
        'quote_stage',
        'quote_status',
        'order_status',
        'contract_status',
        'document_status',
        'inquiry_status',
        'cart_status',
        'campaign_status',
        'email_status',
    ];

    public const array AMOUNT_CANDIDATES = [
        'amount',
        'grand_total',
        'total_amount',
        'estimated_budget',
        'subtotal',
        'price',
    ];

    public const array HOURS_CANDIDATES = [
        'duration_hours',
        'actual_hours',
        'spent_hours',
        'estimated_hours',
    ];

    private const array HEAVY_OR_SENSITIVE_COLUMNS = [
        'description', 'content', 'body', 'body_html', 'body_text', 'html_body', 'text_body', 'raw_mime',
        'raw_headers', 'notes', 'payload', 'password', 'password_hash', 'secret', 'token', 'api_key',
        'c_etag', 'c_uid', 'seller_snapshot_json', 'buyer_snapshot_json',
    ];

    public const array DATE_CANDIDATES = [
        'start_date',
        'received_at',
        'end_date',
        'target_end_date',
        'expected_close_date',
        'payment_due_date',
        'resolution_due',
        'issue_date',
        'signed_date',
        'created_at',
    ];

    /**
     * @param array<string, mixed>       $def
     * @param list<array<string, mixed>> $rawRows
     * @return array<string, mixed>
     */
    public function packageHydratedRelation(
        array $def,
        string $targetMod,
        string $fkKey,
        string $relType,
        array $rawRows,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $route = (string) ($def['target_route_url'] ?? ('/' . str_replace('_', '-', $targetMod)));
        $authorized = [];
        $totalAmount = 0.0;
        $hasAmount = false;
        $totalHours = 0.0;
        $hasHours = false;
        $canActEdit = $guard->canAction($context, 'edit', $targetMod);

        foreach ($rawRows as $row) {
            $subject = $row + ['module_name' => $targetMod];
            if (!$guard->canRecord($context, $subject, 'read')) {
                continue;
            }
            $canEditRow = $canActEdit && (int) ($row['is_locked'] ?? 0) !== 1
                && $guard->canRecord($context, $subject, 'edit');
            $readableRow = $this->filterReadableColumns($row, $targetMod, $context, $guard);
            $amt = $this->extractFirstFloat($readableRow, self::AMOUNT_CANDIDATES);
            if ($amt !== null) {
                $totalAmount += $amt;
                $hasAmount = true;
            }
            $hrs = $this->extractFirstFloat($readableRow, self::HOURS_CANDIDATES);
            if ($hrs !== null) {
                $totalHours += $hrs;
                $hasHours = true;
            }
            $item = $this->formatSummaryItem($readableRow, $targetMod, $route, $amt, $hrs, $canEditRow);
            if (($def['_parent_module'] ?? '') === 'companies' && (int) ($def['_parent_id'] ?? 0) > 0) {
                $item['party_roles'] = CounterpartyRolesTransformer::resolveCompanyRoles(
                    $row,
                    (int) $def['_parent_id']
                );
            }
            $authorized[] = $item;
        }

        $modLabel = trim((string) ($def['target_module_label'] ?? ''));

        $maxItems = max(5, (int) ($def['_max_items'] ?? 100));

        return [
            'name'             => (string) ($def['name'] ?? $targetMod),
            'label'            => $modLabel !== '' ? $modLabel : (string) ($def['label'] ?? ucfirst($targetMod)),
            'target_module'    => $targetMod,
            'route_url'        => $route,
            'icon_class'       => (string) ($def['target_icon'] ?? 'bi bi-folder2-open'),
            'relation_type'    => $relType,
            'is_mm'            => $relType === 'M:M',
            'target_field_key' => $fkKey,
            'can_create'       => $this->canCreateInRelation($def, $relType, $targetMod, $context, $guard),
            'can_link'         => $this->canLinkInRelation($def, $relType, $targetMod, $context, $guard),
            'total_count'      => count($authorized),
            'total_amount'     => $hasAmount ? round($totalAmount, 2) : null,
            'total_hours'      => $hasHours ? round($totalHours, 2) : null,
            'items'            => array_slice($authorized, 0, 5),
            'all_items'        => array_slice($authorized, 0, $maxItems),
        ];
    }

    /** @param array<string, mixed> $def */
    private function canCreateInRelation(
        array $def, string $relType, string $targetMod, PermissionContext $context, PermissionGuard $guard,
    ): bool {
        $allowedRaw = json_decode((string) ($def['allowed_actions'] ?? '[]'), true);
        if (!is_array($allowedRaw)) {
            return false;
        }
        $allowsCreate = in_array('create', $allowedRaw, true)
            || ($relType === 'M:M' && in_array('link', $allowedRaw, true));

        return $allowsCreate && $guard->canAction($context, 'create', $targetMod);
    }

    /** @param array<string, mixed> $def */
    private function canLinkInRelation(
        array $def, string $relType, string $targetMod, PermissionContext $context, PermissionGuard $guard,
    ): bool {
        if ($relType !== 'M:M') {
            return false;
        }
        $allowedRaw = json_decode((string) ($def['allowed_actions'] ?? '[]'), true);
        $allowsLink = is_array($allowedRaw)
            && (in_array('select', $allowedRaw, true) || in_array('link', $allowedRaw, true));
        $canEditParent = (bool) ($def['_can_edit_parent'] ?? true);

        return $allowsLink && $canEditParent && $guard->canView($context, 'module', $targetMod);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function filterReadableColumns(
        array $row,
        string $targetMod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $filtered = [];
        foreach ($row as $col => $val) {
            if ($col === 'id' || $guard->canField($context, $targetMod, (string) $col, 'read')) {
                $filtered[$col] = $val;
            }
        }

        return $filtered;
    }

    /** @param array<string, mixed> $row */
    public function extractDisplayTitle(array $row): string
    {
        $first = trim((string) ($row['first_name'] ?? ''));
        $last = trim((string) ($row['last_name'] ?? ''));
        if ($first !== '' || $last !== '') {
            return trim($first . ' ' . $last);
        }
        $val = $this->extractFirstString($row, self::TITLE_CANDIDATES);

        return $val !== '' ? $val : ('#' . (int) ($row['id'] ?? 0));
    }

    /** @param list<string> $cols */
    public function buildSafeSelectColumns(
        array $cols,
        string $aliasPrefix = '',
        ?PDO $pdo = null,
        ?string $tableName = null,
    ): string {
        $extraScalars = [];
        foreach ($cols as $candCol) {
            if (!in_array($candCol, self::HEAVY_OR_SENSITIVE_COLUMNS, true) && count($extraScalars) < 60) {
                $extraScalars[] = $candCol;
            }
        }
        $wanted = array_values(array_unique(array_merge(
            ['id', 'first_name', 'last_name', 'email', 'phone', 'mobile', 'job_title', 'position', 'currency'],
            RecordSecurityRowReader::SECURITY_COLUMNS,
            self::TITLE_CANDIDATES,
            self::STATUS_CANDIDATES,
            self::AMOUNT_CANDIDATES,
            self::HOURS_CANDIDATES,
            self::DATE_CANDIDATES,
            $extraScalars
        )));
        $rowRef = $this->resolveRowReference($aliasPrefix, $tableName);
        $coOwnersExpr = ($pdo !== null && $tableName !== null && $rowRef !== '')
            ? (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $tableName, $rowRef)
            : null;

        $expressions = [];
        foreach ($wanted as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwnersExpr !== null) {
                $expressions[] = $coOwnersExpr;
            } elseif (in_array($col, $cols, true)) {
                $expressions[] = $aliasPrefix . SqlIdentifierValidator::quote($col);
            }
        }
        if ($expressions === []) {
            $expressions = [$aliasPrefix . '`id`'];
        }

        return implode(', ', $expressions);
    }

    private function resolveRowReference(string $aliasPrefix, ?string $tableName): string
    {
        if ($aliasPrefix !== '') {
            return SqlIdentifierValidator::quote(rtrim($aliasPrefix, '.'));
        }
        if ($tableName !== null && SqlIdentifierValidator::isValid($tableName)) {
            return SqlIdentifierValidator::quote($tableName);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatSummaryItem(
        array $row,
        string $targetMod,
        string $route,
        ?float $amt,
        ?float $hrs,
        bool $canEdit = false,
    ): array {
        $id = (int) ($row['id'] ?? 0);
        $status = $this->extractFirstString($row, self::STATUS_CANDIDATES);
        $date = $this->extractFirstString($row, self::DATE_CANDIDATES);
        $itemUrl = rtrim($route, '/') . '/' . $id;

        $scalarFields = [];
        foreach ($row as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $scalarFields[(string) $k] = $v === null ? '' : trim((string) $v);
            }
        }

        return [
            'id'            => $id,
            'target_module' => $targetMod,
            'title'         => $this->extractDisplayTitle($row),
            'status'        => $status,
            'amount'        => $amt,
            'currency'      => (string) ($row['currency'] ?? ''),
            'hours'         => $hrs,
            'date'          => $date,
            'email'         => (string) ($row['email'] ?? ''),
            'phone'         => (string) ($row['phone'] ?? $row['mobile'] ?? ''),
            'job_title'     => (string) ($row['job_title'] ?? $row['position'] ?? ''),
            'fields'        => $scalarFields,
            'url'           => $itemUrl,
            'can_edit'      => $canEdit,
            'edit_url'      => $canEdit ? ($itemUrl . '/edit') : '',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private function extractFirstString(array $row, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($row[$k]) && trim((string) $row[$k]) !== '') {
                return trim((string) $row[$k]);
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private function extractFirstFloat(array $row, array $keys): ?float
    {
        foreach ($keys as $k) {
            if (isset($row[$k]) && is_numeric($row[$k])) {
                return (float) $row[$k];
            }
        }

        return null;
    }
}
