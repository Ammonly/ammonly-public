<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

use App\Core\Engine\Domain\Service\InlinePicklistCreationServiceInterface;

/**
 * Service for creating new dictionary picklists and their values on the fly during field creation.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class InlinePicklistCreationService implements InlinePicklistCreationServiceInterface
{
    private string $tablePrefix;

    /**
     * InlinePicklistCreationService constructor.
     *
     * @param PDO $pdo Database connection.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Creates a new picklist with given values and returns its newly created ID.
     *
     * @param int $moduleId Target module ID.
     * @param string $fieldLabel Field label for auto-naming picklist.
     * @param string $fieldKey Field machine key.
     * @param string|null $customPicklistName Optional custom picklist name or label.
     * @param string|array<int, string> $rawValues Values as comma/newline separated string or list of strings.
     * @param int $actorUserId Actor user ID creating the picklist.
     * @return int Created picklist record ID.
     * @throws InvalidArgumentException When validation fails.
     */
    public function createInlinePicklist(
        int $moduleId,
        string $fieldLabel,
        string $fieldKey,
        ?string $customPicklistName,
        string|array $rawValues,
        int $actorUserId
    ): int {
        if ($moduleId <= 0) {
            throw new InvalidArgumentException('Valid module ID is required to create an inline picklist.');
        }

        $items = $this->parseStructuredValues($rawValues);
        if ($items === []) {
            throw new InvalidArgumentException('At least one picklist value is required to create a new picklist.');
        }

        $cleanLabel = trim($customPicklistName ?: "{$fieldLabel} options");
        $baseName = $this->slugify($cleanLabel !== '' ? $cleanLabel : "pl_{$fieldKey}");
        $uniqueName = $this->resolveUniquePicklistName($moduleId, $baseName);

        $startedTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTransaction = true;
        }

        try {
            $picklistId = $this->insertPicklistHeader(
                $moduleId,
                $uniqueName,
                $cleanLabel,
                $actorUserId
            );

            $this->insertPicklistValues($picklistId, $items, $actorUserId);

            if ($startedTransaction) {
                $this->pdo->commit();
            }

            return $picklistId;
        } catch (\Exception $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Parses raw input values into a clean list of string labels.
     *
     * @param string|array<int, mixed> $rawValues
     * @return list<string>
     */
    public function parseRawValues(string|array $rawValues): array
    {
        if (is_array($rawValues)) {
            $cleaned = [];
            foreach ($rawValues as $val) {
                $strVal = is_array($val) ? (string) ($val['label'] ?? '') : (string) $val;
                $trimmed = trim($strVal);
                if ($trimmed !== '') {
                    $cleaned[] = $trimmed;
                }
            }
            return array_values(array_unique($cleaned));
        }

        $lines = preg_split('/[\r\n,;]+/', $rawValues) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $cleaned[] = $trimmed;
            }
        }

        return array_values(array_unique($cleaned));
    }

    /**
     * Parses raw or structured input values into normalized item arrays.
     *
     * @param string|array<int, mixed> $rawValues
     * @return list<array{label: string, value: ?string, color: ?string, icon_class: ?string, is_default: ?int}>
     */
    public function parseStructuredValues(string|array $rawValues): array
    {
        if (is_string($rawValues) && str_starts_with(trim($rawValues), '[')) {
            $decoded = json_decode($rawValues, true);
            if (is_array($decoded)) {
                $rawValues = $decoded;
            }
        }

        if (is_array($rawValues)) {
            return $this->normalizeArrayItems($rawValues);
        }

        $result = [];
        foreach ($this->parseRawValues($rawValues) as $label) {
            $result[] = [
                'label'      => $label,
                'value'      => null,
                'color'      => null,
                'icon_class' => null,
                'is_default' => null,
            ];
        }

        return $result;
    }

    /**
     * @param array<int|string, mixed> $items
     * @return list<array{label: string, value: ?string, color: ?string, icon_class: ?string, is_default: ?int}>
     */
    private function normalizeArrayItems(array $items): array
    {
        $result = [];
        $seenLabels = [];

        foreach ($items as $item) {
            $label = trim(is_array($item) ? (string) ($item['label'] ?? '') : (string) $item);
            if ($label === '' || isset($seenLabels[$label])) {
                continue;
            }
            $seenLabels[$label] = true;
            $result[] = $this->buildNormalizedPicklistItem($item, $label);
        }

        return $result;
    }

    /**
     * @return array{label: string, value: ?string, color: ?string, icon_class: ?string, is_default: ?int}
     */
    private function buildNormalizedPicklistItem(mixed $item, string $label): array
    {
        if (!is_array($item)) {
            return [
                'label'      => $label,
                'value'      => null,
                'color'      => null,
                'icon_class' => null,
                'is_default' => null,
            ];
        }

        $isDef = array_key_exists('is_default', $item) ? ((int) !empty($item['is_default'])) : null;

        return [
            'label'      => $label,
            'value'      => $this->extractTrimmedItemField($item, 'value'),
            'color'      => $this->extractTrimmedItemField($item, 'color'),
            'icon_class' => $this->extractTrimmedItemField($item, 'icon_class'),
            'is_default' => $isDef,
        ];
    }

    /** @param array<int|string, mixed> $item */
    private function extractTrimmedItemField(array $item, string $key): ?string
    {
        if (empty($item[$key])) {
            return null;
        }
        $trimmed = trim((string) $item[$key]);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Resolves a unique picklist name within the module.
     */
    private function resolveUniquePicklistName(int $moduleId, string $baseName): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_records');
        $stmt = $this->pdo->prepare("SELECT id FROM {$table} WHERE module_id = :mod AND name = :name LIMIT 1");

        $candidate = $baseName;
        $counter = 1;

        while (true) {
            $stmt->execute([':mod' => $moduleId, ':name' => $candidate]);
            if ($stmt->fetchColumn() === false) {
                return $candidate;
            }
            $counter++;
            $candidate = "{$baseName}_{$counter}";
        }
    }

    /**
     * Inserts the picklist parent record.
     */
    private function insertPicklistHeader(
        int $moduleId,
        string $name,
        string $label,
        int $actorUserId
    ): int {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_records');
        $sql = "INSERT INTO {$table} (
            module_id, name, label, description, is_active, is_system, special_access, created_by, owner
        ) VALUES (
            :module_id, :name, :label, :description, 1, 0, 1, :created_by, :owner
        )";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module_id'   => $moduleId,
            ':name'        => $name,
            ':label'       => $label,
            ':description' => "Auto-created dictionary for field {$label}",
            ':created_by'  => $actorUserId > 0 ? $actorUserId : 1,
            ':owner'       => $actorUserId > 0 ? $actorUserId : 1,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Inserts picklist values into the database.
     *
     * @param int $picklistId
     * @param list<array{label: string, value: ?string, color: ?string, icon_class: ?string, is_default: ?int}> $items
     * @param int $actorUserId
     */
    private function insertPicklistValues(int $picklistId, array $items, int $actorUserId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $sql = "INSERT INTO {$table} (
            picklist_id, value, label, color, icon_class, sort_order, is_default, is_editable, is_active,
            created_by, owner
        ) VALUES (
            :picklist_id, :value, :label, :color, :icon_class, :sort_order, :is_default, 1, 1,
            :created_by, :owner
        )";

        $stmt = $this->pdo->prepare($sql);
        $sortOrder = 10;
        $usedCodes = [];
        $hasExplicitDefault = array_any($items, static fn(array $it): bool => !empty($it['is_default']));
        $effectiveOwner = $actorUserId > 0 ? $actorUserId : 1;

        foreach ($items as $idx => $item) {
            $code = $this->resolveUniqueValueCode($item, $usedCodes);
            $fallbackDefault = (!$hasExplicitDefault && $idx === 0) ? 1 : 0;

            $stmt->execute([
                ':picklist_id' => $picklistId,
                ':value'       => $code,
                ':label'       => $item['label'],
                ':color'       => $item['color'] ?? null,
                ':icon_class'  => $item['icon_class'] ?? null,
                ':sort_order'  => $sortOrder,
                ':is_default'  => $item['is_default'] ?? $fallbackDefault,
                ':created_by'  => $effectiveOwner,
                ':owner'       => $effectiveOwner,
            ]);

            $sortOrder += 10;
        }
    }

    /**
     * @param array{label: string, value: ?string, color: ?string, icon_class: ?string, is_default: ?int} $item
     * @param array<string, bool>                                                                          $usedCodes
     */
    private function resolveUniqueValueCode(array $item, array &$usedCodes): string
    {
        $baseCode = $this->slugify(!empty($item['value']) ? $item['value'] : $item['label']);
        $code = $baseCode;
        $codeCounter = 1;
        while (isset($usedCodes[$code])) {
            $codeCounter++;
            $code = "{$baseCode}_{$codeCounter}";
        }
        $usedCodes[$code] = true;

        return $code;
    }

    /**
     * Converts string label into snake_case identifier slug.
     */
    public function slugify(string $label): string
    {
        $slug = mb_strtolower($label, 'UTF-8');
        $slug = (string) preg_replace('/[^\w]+/u', '_', $slug);

        return trim($slug, '_') ?: 'val_' . time();
    }
}
