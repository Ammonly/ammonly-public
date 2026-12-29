<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Projects single-row secondary cell descriptors (with resolved field `key` and `label` metadata
 * for both explicit and default columns), derives block display column headers, and compares items
 * for column sorting across 360° relation blocks and relation list modals.
 */
final readonly class Relation360SingleRowCellProjector
{
    public const array PERSON_TITLE_KEYS = ['first_name', 'last_name', 'formatted_name', 'full_name'];
    private const array PICKLIST_UITYPES = [
        UiTypeId::SingleSelect->value,
        UiTypeId::MultiSelect->value,
        UiTypeId::SpecialAccess->value,
    ];

    /**
     * @param list<array<string, mixed>>                          $items
     * @param list<string>                                        $cols
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     display_columns: list<array{key: string, label: string, is_numeric: bool}>
     * }
     */
    public function projectRowsAndColumns(
        array $items,
        array $cols,
        string $statusField,
        array $colMetaMap,
        bool $alignAllSlots,
    ): array {
        $projected = [];
        $colHeaderMap = [];
        foreach ($items as $it) {
            $row = $this->projectSingleRowCells($it, $cols, $statusField, $colMetaMap, $alignAllSlots);
            foreach ($row['secondary_cells'] as $cell) {
                $ck = (string) ($cell['key'] ?? '');
                if ($ck !== '' && !isset($colHeaderMap[$ck]) && count($colHeaderMap) < 3) {
                    $colHeaderMap[$ck] = [
                        'key'        => $ck,
                        'label'      => (string) ($cell['label'] ?? $ck),
                        'is_numeric' => (bool) ($cell['is_numeric'] ?? false),
                    ];
                }
            }
            $projected[] = $row;
        }

        return [
            'rows'            => $projected,
            'display_columns' => array_values($colHeaderMap),
        ];
    }

    /**
     * @param array<string, mixed>                                $item
     * @param list<string>                                        $cols
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return array<string, mixed>
     */
    public function projectSingleRowCells(
        array $item,
        array $cols,
        string $statusField,
        array $colMetaMap,
        bool $alignAllSlots,
        int $maxCells = 3,
    ): array {
        if ($cols === []) {
            return $this->projectDefaultSingleRowCells($item, $statusField, $colMetaMap);
        }
        $primaryText = trim((string) ($item['title'] ?? '')) ?: ('#' . (int) ($item['id'] ?? 0));
        $item['primary_text'] = $primaryText;
        $secondary = [];
        foreach ($cols as $colKey) {
            if ($this->columnDuplicatesPrimaryLink($item, $colKey, $primaryText)) {
                continue;
            }
            $val = $this->formatColumnDisplay($item, $colKey);
            if ($val !== '' || $alignAllSlots) {
                $secondary[] = $this->buildCellDescriptor($colKey, $val, $statusField, $colMetaMap);
                if (count($secondary) === $maxCells) {
                    break;
                }
            }
        }
        $item['secondary_cells'] = $secondary;

        return $item;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    public function compareItems(array $a, array $b, string $sortKey, bool $asc): int
    {
        if ($sortKey === 'primary' || $sortKey === 'title') {
            $va = trim((string) ($a['primary_text'] ?? $a['title'] ?? ''));
            $vb = trim((string) ($b['primary_text'] ?? $b['title'] ?? ''));
        } else {
            $va = $this->readItemField($a, $sortKey);
            $vb = $this->readItemField($b, $sortKey);
        }
        $cmp = (is_numeric($va) && is_numeric($vb)) ? ((float) $va <=> (float) $vb) : strnatcasecmp($va, $vb);

        return $asc ? $cmp : -$cmp;
    }

    /** @param array<string, mixed> $item */
    public function readItemField(array $item, string $key): string
    {
        $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];
        if (array_key_exists($key, $fields)) {
            return trim((string) $fields[$key]);
        }

        return isset($item[$key]) && is_scalar($item[$key]) ? trim((string) $item[$key]) : '';
    }

    /** @param array<string, mixed> $item */
    public function formatColumnDisplay(array $item, string $colKey): string
    {
        $raw = $this->readItemField($item, $colKey);
        if ($raw !== '' && in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true) && is_numeric($raw)) {
            $cur = trim((string) ($item['currency'] ?? ''));

            return number_format((float) $raw, 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
        }

        return ($raw !== '' && in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true) && strlen($raw) >= 10)
            ? substr($raw, 0, 10) : $raw;
    }

    /**
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return array<string, mixed>
     */
    public function buildCellDescriptor(
        string $colKey,
        string $val,
        string $statusField,
        array $colMetaMap,
    ): array {
        $uiId = (int) ($colMetaMap[$colKey]['uitype_id'] ?? UiTypeId::StringInput->value);
        $ui = UiTypeId::tryFrom($uiId);
        $isStatus = $colKey === $statusField || in_array($colKey, Relation360RowProjector::STATUS_CANDIDATES, true);
        $isNum = in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true)
            || in_array($colKey, Relation360RowProjector::HOURS_CANDIDATES, true)
            || in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true)
            || $ui === UiTypeId::PhoneInput
            || ($ui !== null && $ui->isNumeric());

        return [
            'key'         => $colKey,
            'label'       => (string) ($colMetaMap[$colKey]['label'] ?? ucfirst(str_replace('_', ' ', $colKey))),
            'text'        => $val !== '' ? $val : '—',
            'is_empty'    => $val === '',
            'is_status'   => $isStatus,
            'is_picklist' => in_array($uiId, self::PICKLIST_UITYPES, true),
            'is_numeric'  => $isNum,
        ];
    }

    /**
     * @param array<string, mixed>                                $item
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return array<string, mixed>
     */
    private function projectDefaultSingleRowCells(array $item, string $statusField, array $colMetaMap): array
    {
        $item['primary_text'] = (string) ($item['title'] ?? ('#' . ($item['id'] ?? 0)));
        $secondary = [];
        $status = trim((string) ($item['status'] ?? ''));
        $jobTitle = trim((string) ($item['job_title'] ?? ''));
        if ($status !== '') {
            $stKey = $statusField !== ''
                ? $statusField
                : $this->detectPopulatedKey($item, Relation360RowProjector::STATUS_CANDIDATES, 'status');
            $secondary[] = [
                'key'         => $stKey,
                'label'       => (string) ($colMetaMap[$stKey]['label'] ?? 'Status'),
                'text'        => $status,
                'is_empty'    => false,
                'is_status'   => true,
                'is_picklist' => true,
                'is_numeric'  => false,
            ];
        } elseif ($jobTitle !== '') {
            $jtKey = $this->readItemField($item, 'job_title') !== '' ? 'job_title' : 'position';
            $secondary[] = [
                'key'         => $jtKey,
                'label'       => (string) ($colMetaMap[$jtKey]['label'] ?? 'Job Title'),
                'text'        => $jobTitle,
                'is_empty'    => false,
                'is_status'   => false,
                'is_picklist' => false,
                'is_numeric'  => false,
            ];
        }
        $metric = $this->resolveDefaultMetricDescriptor($item, $colMetaMap);
        if ($metric !== null) {
            $secondary[] = $metric;
        }
        $item['secondary_cells'] = array_slice($secondary, 0, 2);

        return $item;
    }

    /**
     * @param array<string, mixed>                                $item
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap
     * @return array<string, mixed>|null
     */
    private function resolveDefaultMetricDescriptor(array $item, array $colMetaMap): ?array
    {
        $cell = null;
        if (($item['amount'] ?? null) !== null) {
            $cur = trim((string) ($item['currency'] ?? ''));
            $k = $this->detectPopulatedKey($item, Relation360RowProjector::AMOUNT_CANDIDATES, 'amount');
            $txt = number_format((float) $item['amount'], 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
            $cell = $this->makeDefaultMetricCell($k, (string) ($colMetaMap[$k]['label'] ?? 'Amount'), $txt);
        } elseif (($item['hours'] ?? null) !== null) {
            $k = $this->detectPopulatedKey($item, Relation360RowProjector::HOURS_CANDIDATES, 'duration_hours');
            $txt = number_format((float) $item['hours'], 1, '.', '') . ' h';
            $cell = $this->makeDefaultMetricCell($k, (string) ($colMetaMap[$k]['label'] ?? 'Hours'), $txt);
        } elseif (trim((string) ($item['phone'] ?? '')) !== '') {
            $phone = trim((string) $item['phone']);
            $k = $this->readItemField($item, 'phone') !== '' ? 'phone' : 'mobile';
            $cell = $this->makeDefaultMetricCell($k, (string) ($colMetaMap[$k]['label'] ?? 'Phone'), $phone);
        } else {
            $date = substr(trim((string) ($item['date'] ?? '')), 0, 10);
            if ($date !== '') {
                $k = $this->detectPopulatedKey($item, Relation360RowProjector::DATE_CANDIDATES, 'created_at');
                $cell = $this->makeDefaultMetricCell($k, (string) ($colMetaMap[$k]['label'] ?? 'Date'), $date);
            }
        }

        return $cell;
    }

    /** @return array<string, mixed> */
    private function makeDefaultMetricCell(string $key, string $label, string $text): array
    {
        return [
            'key' => $key, 'label' => $label, 'text' => $text,
            'is_empty' => false, 'is_status' => false, 'is_picklist' => false, 'is_numeric' => true,
        ];
    }

    /** @param array<string, mixed> $item @param list<string> $candidates */
    private function detectPopulatedKey(array $item, array $candidates, string $fallback): string
    {
        foreach ($candidates as $k) {
            if ($this->readItemField($item, $k) !== '') {
                return $k;
            }
        }

        return $fallback;
    }

    /** @param array<string, mixed> $item */
    private function columnDuplicatesPrimaryLink(array $item, string $colKey, string $primaryText): bool
    {
        $hasPerson = $this->readItemField($item, 'first_name') !== ''
            || $this->readItemField($item, 'last_name') !== '';
        if ($hasPerson && in_array($colKey, self::PERSON_TITLE_KEYS, true)) {
            return true;
        }
        if (!in_array($colKey, Relation360RowProjector::TITLE_CANDIDATES, true)) {
            return false;
        }
        $val = $this->formatColumnDisplay($item, $colKey);

        return $val !== '' && mb_strtolower($val) === mb_strtolower($primaryText);
    }
}
