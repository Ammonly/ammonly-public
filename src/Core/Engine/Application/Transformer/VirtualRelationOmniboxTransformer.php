<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Virtual Multi-Module Relations Omnibox Transformer (`UIType 7011`).
 *
 * Automatically discovers `UIType 7008` (`relation_polymorphic`) fields in a module (or an explicit
 * `validation_rules.composite_fields` subset) and formats them into both a human-readable summary
 * and structured clickable entity badge descriptors (`_badges`).
 */
final class VirtualRelationOmniboxTransformer implements UiTypeTransformerInterface
{
    private const array SUPPORTED_TYPES = ['virtual_relation_omnibox', '7011'];

    private const array MODULE_COLORS = [
        'companies'      => 'primary',
        'partners'       => 'indigo',
        'suppliers'      => 'teal',
        'contacts'       => 'azure',
        'opportunities'  => 'warning',
        'contracts'      => 'purple',
        'projects'       => 'info',
        'campaigns'      => 'indigo',
        'tickets'        => 'danger',
        'quotes'         => 'secondary',
        'orders'         => 'success',
        'invoices'       => 'teal',
        'cost_invoices'  => 'secondary',
        'project_stages' => 'info',
        'project_tasks'  => 'primary',
    ];

    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED_TYPES, true);
    }

    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null) {
            return '';
        }
        if (is_array($rawValue)) {
            return self::formatOmniboxRecord($rawValue, $field, [])['text'];
        }

        return (string) $rawValue;
    }

    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        return null;
    }

    /**
     * Resolves the constituent `UIType 7008` fields managed by `$omniboxField`.
     *
     * @param array<int, FieldMetadata> $moduleFields
     * @return list<FieldMetadata>
     */
    public static function resolveConstituentFields(FieldMetadata $omniboxField, array $moduleFields): array
    {
        $explicitKeys = $omniboxField->getCompositeFields();
        $polyFields = [];
        foreach ($moduleFields as $candidate) {
            if ($candidate->uitypeName !== 'relation_polymorphic' && $candidate->uitypeName !== '7008') {
                continue;
            }
            if ($explicitKeys !== [] && !in_array($candidate->fieldKey, $explicitKeys, true)) {
                continue;
            }
            $polyFields[] = $candidate;
        }

        if ($explicitKeys !== [] && $polyFields !== []) {
            usort(
                $polyFields,
                static fn(FieldMetadata $a, FieldMetadata $b): int =>
                    (int) array_search($a->fieldKey, $explicitKeys, true)
                    <=> (int) array_search($b->fieldKey, $explicitKeys, true)
            );
        }

        return $polyFields;
    }

    /**
     * Formats linked `UIType 7008` slot values on `$record` into display text and structured badge pills.
     *
     * @param array<string, mixed>      $record
     * @param array<int, FieldMetadata> $moduleFields
     * @return array{
     *     text: string,
     *     badges: list<array{
     *         slot: string,
     *         slot_label: string,
     *         module: string,
     *         id: int,
     *         label: string,
     *         color: string,
     *         icon: string,
     *         linkable: bool
     *     }>
     * }
     */
    public static function formatOmniboxRecord(
        array $record,
        FieldMetadata $omniboxField,
        array $moduleFields,
    ): array {
        $slots = self::resolveConstituentFields($omniboxField, $moduleFields);
        $slotKeys = $slots !== []
            ? array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $slots)
            : $omniboxField->getCompositeFields();
        $slotMap = [];
        foreach ($slots as $slotField) {
            $slotMap[$slotField->fieldKey] = $slotField;
        }

        $labels = [];
        $badges = [];
        $seenTargets = [];

        foreach ($slotKeys as $slotKey) {
            $parsed = self::extractSlotReference($record, $slotKey);
            if ($parsed === null) {
                continue;
            }
            $dedupKey = $parsed['module'] . ':' . $parsed['id'];
            if (isset($seenTargets[$dedupKey])) {
                continue;
            }
            $seenTargets[$dedupKey] = true;
            $badge = self::buildOmniboxBadge($record, $slotKey, $parsed, $slotMap[$slotKey] ?? null);
            if ($badge !== null) {
                $labels[] = $badge['label'];
                $badges[] = $badge;
            }
        }

        return [
            'text'   => implode(' · ', $labels),
            'badges' => $badges,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{module: string, id: int}|null
     */
    private static function extractSlotReference(array $record, string $slotKey): ?array
    {
        $parsed = PolymorphicRelationTransformer::parse($record[$slotKey] ?? null);
        if ($parsed !== null || !isset($record[$slotKey . '_module'], $record[$slotKey . '_id'])) {
            return $parsed;
        }

        return PolymorphicRelationTransformer::parse([
            'module' => $record[$slotKey . '_module'],
            'id'     => $record[$slotKey . '_id'],
        ]);
    }

    /**
     * @param array<string, mixed>         $record
     * @param array{module: string, id: int} $parsed
     * @return array{
     *     slot: string, slot_label: string, module: string, id: int,
     *     label: string, color: string, icon: string, linkable: bool
     * }|null
     */
    private static function buildOmniboxBadge(
        array $record,
        string $slotKey,
        array $parsed,
        ?FieldMetadata $slotMeta,
    ): ?array {
        $unlinked = !empty($record[$slotKey . '_unlinked']);
        $rawLabel = trim((string) ($record[$slotKey . '_label'] ?? ''));
        if ($unlinked && $rawLabel === '') {
            return null;
        }
        $displayLabel = $rawLabel !== '' ? $rawLabel : ('#' . $parsed['id']);

        return [
            'slot'       => $slotKey,
            'slot_label' => $slotMeta !== null ? $slotMeta->label : $slotKey,
            'module'     => $parsed['module'],
            'id'         => $parsed['id'],
            'label'      => $displayLabel,
            'color'      => self::MODULE_COLORS[$parsed['module']] ?? 'primary',
            'icon'       => self::resolveModuleIcon($parsed['module'], $slotMeta),
            'linkable'   => !$unlinked,
        ];
    }

    private static function resolveModuleIcon(string $moduleName, ?FieldMetadata $slotField): string
    {
        if ($slotField !== null) {
            foreach ($slotField->getAllowedRelationModuleCatalog() as $entry) {
                if ($entry['name'] === $moduleName) {
                    return $entry['icon'];
                }
            }
        }

        return 'bi bi-link-45deg';
    }
}
