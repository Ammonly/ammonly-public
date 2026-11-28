<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain helper handling field value transformations, picklist mapping inversion, and payload diffs.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class SyncFieldValueTransformer
{
    /**
     * Applies value transformation rules (picklist_map, static, boolean conversion).
     */
    public function applyTransformation(mixed $value, string $transType, mixed $transRule): mixed
    {
        return match ($transType) {
            'static'         => is_string($transRule) ? $transRule : $value,
            'boolean_to_int' => (int) (bool) $value,
            'int_to_boolean' => (bool) $value,
            'picklist_map'   => $this->applyPicklistMap($value, $transRule),
            default          => $value,
        };
    }

    /**
     * Inverts a picklist mapping dictionary for reverse synchronization.
     *
     * @return array<string, mixed>
     */
    public function invertPicklistRule(mixed $rule): array
    {
        $map = $this->decodePicklistMap($rule);
        $inverted = [];
        foreach ($map as $k => $v) {
            if ($k !== '*' && (is_string($v) || is_int($v))) {
                $inverted[(string) $v] = $k;
            }
        }

        return $inverted;
    }

    /**
     * Maps picklist values according to JSON dictionary or array mapping rules.
     */
    public function applyPicklistMap(mixed $value, mixed $rule): mixed
    {
        $map = $this->decodePicklistMap($rule);
        $strVal = (string) $value;
        if (array_key_exists($strVal, $map)) {
            return $map[$strVal];
        }

        return $map['*'] ?? $value;
    }

    /**
     * Computes field-level diff between original and current associative states.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $current
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function computeDiff(array $original, array $current): array
    {
        $diff = [];
        $allKeys = array_unique(array_merge(array_keys($original), array_keys($current)));

        foreach ($allKeys as $key) {
            $oldVal = $original[$key] ?? null;
            $newVal = $current[$key] ?? null;
            if ($oldVal !== $newVal) {
                $diff[$key] = ['old' => $oldVal, 'new' => $newVal];
            }
        }

        return $diff;
    }

    /** @return array<int|string, mixed> */
    private function decodePicklistMap(mixed $rule): array
    {
        if (is_string($rule)) {
            $decoded = json_decode($rule, true);
            $map = is_array($decoded) ? ($decoded['mapping'] ?? $decoded) : [];

            return is_array($map) ? $map : [];
        }
        if (is_array($rule)) {
            $map = $rule['mapping'] ?? $rule;

            return is_array($map) ? $map : [];
        }

        return [];
    }
}
