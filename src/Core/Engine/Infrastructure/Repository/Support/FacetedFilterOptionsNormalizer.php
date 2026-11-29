<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Stringable;

/**
 * Normalizes flat scalar maps, option item lists, and nested tree structures into `{id, label}` options.
 *
 * @package App\Core\Engine\Infrastructure\Repository\Support
 */
final readonly class FacetedFilterOptionsNormalizer
{
    /** @var list<string> */
    private const array NON_OPTION_KEYS = [
        'allowed_modules',
        'target_modules',
        'tree_template_id',
        'module',
        'config',
        'columns',
        'source',
    ];

    /**
     * @param array<int|string, mixed> $rawOptions
     * @return list<array{id: string, label: string}>
     */
    public static function flatten(array $rawOptions): array
    {
        $options = [];
        $seen = [];
        self::collectEntries($rawOptions, $options, $seen);

        return $options;
    }

    /**
     * @param array<int|string, mixed>            $rawOptions
     * @param list<array{id: string, label: string}> &$options
     * @param array<string, bool>                 &$seen
     */
    private static function collectEntries(array $rawOptions, array &$options, array &$seen): void
    {
        foreach ($rawOptions as $key => $entry) {
            if (is_string($key) && in_array($key, self::NON_OPTION_KEYS, true)) {
                continue;
            }
            if (is_scalar($entry) || $entry instanceof Stringable) {
                self::pushOption((string) $key, (string) $entry, $options, $seen);
            } elseif (is_array($entry)) {
                self::collectArrayEntry($entry, $options, $seen);
            }
        }
    }

    /**
     * @param array<int|string, mixed>            $entry
     * @param list<array{id: string, label: string}> &$options
     * @param array<string, bool>                 &$seen
     */
    private static function collectArrayEntry(array $entry, array &$options, array &$seen): void
    {
        $rawId = $entry['id'] ?? $entry['value'] ?? $entry['code'] ?? null;
        if (is_scalar($rawId)) {
            $id = trim((string) $rawId);
            $rawLabel = $entry['label'] ?? $entry['name'] ?? $entry['text'] ?? $id;
            $label = (is_scalar($rawLabel) || $rawLabel instanceof Stringable) ? (string) $rawLabel : $id;
            self::pushOption($id, $label, $options, $seen);
        }
        if (is_array($entry['children'] ?? null)) {
            self::collectEntries($entry['children'], $options, $seen);
        }
    }

    /**
     * @param list<array{id: string, label: string}> &$options
     * @param array<string, bool>                 &$seen
     */
    private static function pushOption(string $id, string $label, array &$options, array &$seen): void
    {
        if ($id !== '' && !isset($seen[$id])) {
            $seen[$id] = true;
            $options[] = ['id' => $id, 'label' => $label];
        }
    }
}
