<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Domain\Model\SearchResult;

/**
 * Hydrates authorized SQL search result rows into immutable SearchResult value objects
 * with CBAC field redaction, record-level BOLA checks, relevance scoring, and snippets.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final readonly class SearchResultHydrator
{
    /** @var list<string> */
    private const array TITLE_PRIORITY_KEYS = [
        'name', 'title', 'subject', 'formatted_name', 'product_name', 'service_name', 'field_key', 'label',
        'last_name', 'ticket_number', 'ticket_no', 'contract_number', 'contract_no', 'quote_number',
        'order_number', 'invoice_number', 'code', 'username',
    ];

    /**
     * Resolves the best display title field among readable module fields.
     *
     * @param list<FieldMetadata> $fields
     */
    public function resolveTitleField(array $fields): FieldMetadata
    {
        foreach (self::TITLE_PRIORITY_KEYS as $key) {
            foreach ($fields as $field) {
                if ($field->fieldKey === $key) {
                    return $field;
                }
            }
        }

        return $fields[0];
    }

    /**
     * Hydrates a single DB row into a SearchResult or returns null if the actor cannot access it.
     *
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     */
    public function hydrate(
        PermissionGuard $guard,
        ModuleMetadata $mod,
        array $row,
        FieldMetadata $titleField,
        array $fields,
        string $term,
        PermissionContext $ctx
    ): ?SearchResult {
        $payload = $row + ['module_name' => $mod->name];
        if (!$this->isRowAccessible($guard, $mod, $row, $payload, $ctx)) {
            return null;
        }

        $id = (int) $row['id'];
        $rawTitle = $guard->canField($ctx, $mod->name, $titleField->fieldKey, 'read')
            ? (string) ($row['_title'] ?? ($row[$titleField->fieldKey] ?? ''))
            : '';
        $title = $rawTitle !== '' ? $rawTitle : sprintf('#%d', $id);
        $termLower = mb_strtolower(trim($term));
        [$matchedKey, $matchedLabel, $snippet, $fieldItems] = $this->collectFieldMatches(
            $guard,
            $mod->name,
            $row,
            $fields,
            $titleField,
            $term,
            $ctx
        );
        if ($snippet === '') {
            $snippet = $title;
        }

        $titleLower = mb_strtolower($title);
        $bonus = match (true) {
            $titleLower === $termLower                => 10.0,
            str_starts_with($titleLower, $termLower)  => 5.0,
            str_contains($titleLower, $termLower)     => 3.0,
            default                                   => 1.0,
        };
        $baseRoute = $mod->routeUrl !== '' ? '/' . trim($mod->routeUrl, '/') : '/' . trim($mod->name, '/');
        $isAssigned = array_key_exists('_is_assigned', $row)
            ? !empty($row['_is_assigned'])
            : $guard->isRecordOwner($ctx, $payload);

        return new SearchResult(
            id: $id,
            moduleName: $mod->name,
            moduleLabel: $mod->label,
            iconClass: $mod->getIconClass(),
            title: $title,
            matchedField: $matchedKey,
            matchedFieldLabel: $matchedLabel,
            snippet: $snippet,
            url: sprintf('%s/%d', $baseRoute, $id),
            score: (isset($row['_score']) ? (float) $row['_score'] : 10.0) + $bonus,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            isAssigned: $isAssigned,
            isAccessible: true,
            fields: $fieldItems
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $payload
     */
    private function isRowAccessible(
        PermissionGuard $guard,
        ModuleMetadata $mod,
        array $row,
        array $payload,
        PermissionContext $ctx
    ): bool {
        if (
            (array_key_exists('special_access', $row) && (int) $row['special_access'] !== 1)
            || (array_key_exists('_is_accessible', $row) && empty($row['_is_accessible']))
        ) {
            return false;
        }

        if (TierAccessPolicy::hasCompanyIsolationForContext($ctx) && !$guard->canRecord($ctx, $payload, 'read')) {
            return false;
        }

        return !array_key_exists('owner', $row)
            || !$guard->shouldApplyOwnerScope($mod, $ctx)
            || $guard->canRecord($ctx, $payload, 'read');
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     * @return array{0: string, 1: string, 2: string, 3: list<array<string, mixed>>}
     */
    private function collectFieldMatches(
        PermissionGuard $guard,
        string $modName,
        array $row,
        array $fields,
        FieldMetadata $tField,
        string $term,
        PermissionContext $ctx
    ): array {
        [$matchedKey, $matchedLabel, $snippet, $matchedAssigned, $fieldItems] = [
            $tField->fieldKey, $tField->label, '', false, [],
        ];
        $termLower = mb_strtolower(trim($term));
        foreach ($fields as $f) {
            $val = $guard->canField($ctx, $modName, $f->fieldKey, 'read')
                ? trim((string) ($row[$f->fieldKey] ?? ''))
                : '';
            if ($val === '') {
                continue;
            }
            $isMatch = $termLower !== '' && str_contains(mb_strtolower($val), $termLower);
            if ($isMatch && !$matchedAssigned) {
                [$matchedKey, $matchedLabel, $snippet, $matchedAssigned] = [
                    $f->fieldKey, $f->label, $this->extractSnippet($val, $term), true,
                ];
            }
            $fieldItems[] = [
                'key'     => $f->fieldKey,
                'label'   => $f->label,
                'value'   => $this->extractSnippet($val, $term),
                'uitype'  => $f->uitypeName,
                'matched' => $isMatch,
            ];
        }

        return [$matchedKey, $matchedLabel, $snippet, $fieldItems];
    }

    private function extractSnippet(string $text, string $term): string
    {
        $len = mb_strlen($text);
        if ($len <= 100) {
            return $text;
        }
        $pos = mb_stripos($text, $term);
        if ($pos === false) {
            return mb_substr($text, 0, 97) . '...';
        }
        $start = max(0, $pos - 35);

        return ($start > 0 ? '...' : '') . trim(mb_substr($text, $start, 90)) . ($start + 90 < $len ? '...' : '');
    }
}
