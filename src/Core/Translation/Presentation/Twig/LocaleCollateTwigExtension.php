<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use Collator;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\AttributeExtension;

/**
 * Declarative Twig 3.31+ `AttributeExtension` exposing locale-aware string collation
 * (`collate(a, b, locale)`) and array/record sorting (`|locale_sort(key, locale)`) powered by `ext-intl`.
 */
final class LocaleCollateTwigExtension extends AttributeExtension implements ResettableCacheInterface
{
    /** @var array<string, Collator> */
    private static array $collatorCache = [];

    public function __construct()
    {
        parent::__construct();
        RuntimeMemoryRegistry::register(self::class);
    }

    public static function resetMemoryState(): void
    {
        self::$collatorCache = [];
    }

    /**
     * Compares two strings according to the alphabetical rules of the given locale (accent-aware ICU collation).
     */
    #[AsTwigFunction('collate', isSafe: ['all'], alwaysAllowedInSandbox: true)]
    public static function collate(string $left, string $right, ?string $locale = null): int
    {
        $collator = self::resolveCollator($locale);
        $cmp = $collator?->compare($left, $right);

        return is_int($cmp) ? $cmp : strcmp($left, $right);
    }

    /**
     * Sorts an iterable of strings or associative arrays/objects by localized alphabetical order,
     * preserving associative keys (`value => label` picklist maps) while reindexing sequential lists.
     *
     * @param iterable<mixed> $items
     * @return array<array-key, mixed>
     */
    #[AsTwigFilter('locale_sort')]
    public static function localeSort(iterable $items, ?string $property = null, ?string $locale = null): array
    {
        $arr = is_array($items) ? $items : iterator_to_array($items, true);
        $comparator = static fn(mixed $a, mixed $b): int => self::collate(
            self::extractLabel($a, $property),
            self::extractLabel($b, $property),
            $locale
        );
        if (array_is_list($arr)) {
            usort($arr, $comparator);
        } else {
            uasort($arr, $comparator);
        }

        return $arr;
    }

    /**
     * Re-indexes any iterable as a zero-based sequential list (`array_values`), preventing sparse
     * associative JSON objects after `|filter(...)` or `|map(...)` pipelines.
     *
     * @param iterable<mixed> $items
     * @return list<mixed>
     */
    #[AsTwigFilter('values')]
    public static function values(iterable $items): array
    {
        return is_array($items) ? array_values($items) : iterator_to_array($items, false);
    }

    /**
     * Deduplicates scalar/string values in `O(n)` while preserving first-seen order as a sequential list.
     *
     * @param iterable<mixed> $items
     * @return list<mixed>
     */
    #[AsTwigFilter('unique')]
    public static function unique(iterable $items): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            $key = is_scalar($item) || $item === null
                ? get_debug_type($item) . ':' . (string) $item
                : spl_object_id((object) $item);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * Indexes an iterable of arrays or objects by `$property` in `O(n)` without quadratic `|merge` loops.
     *
     * @param iterable<mixed> $items
     * @return array<string, mixed>
     */
    #[AsTwigFilter('index_by')]
    public static function indexBy(iterable $items, string $property): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $key = self::extractLabel($item, $property);
            if ($key !== '') {
                $indexed[$key] = $item;
            }
        }

        return $indexed;
    }

    private static function extractLabel(mixed $item, ?string $property): string
    {
        $raw = $item;
        if ($property !== null && $property !== '') {
            if (is_array($item)) {
                $raw = $item[$property] ?? '';
            } elseif (is_object($item)) {
                $raw = $item->{$property} ?? '';
            } else {
                $raw = '';
            }
        }

        return is_scalar($raw) ? (string) $raw : '';
    }

    private static function resolveCollator(?string $locale): ?Collator
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($locale ?? 'pl_PL'))) ?: 'pl_PL';
        $normalized = match ($clean) {
            'pl'    => 'pl_PL',
            'en'    => 'en_US',
            default => $clean,
        };
        if (isset(self::$collatorCache[$normalized])) {
            return self::$collatorCache[$normalized];
        }
        $collator = class_exists(Collator::class) ? Collator::create($normalized) : null;
        if ($collator instanceof Collator) {
            BoundedLruMap::put(self::$collatorCache, $normalized, $collator, 8, self::class);
            return $collator;
        }

        return null;
    }
}
