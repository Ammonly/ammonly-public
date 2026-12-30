<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CategoryNodeInterface;

/**
 * Pure Nested-Set and parent-chain graph traversal utilities for `CategoryNodeInterface` hierarchies.
 */
final readonly class CategoryTreeWalker
{
    /**
     * @param list<CategoryNodeInterface> $categories
     * @return list<CategoryNodeInterface>
     */
    public static function flatten(array $categories): array
    {
        $out = [];
        foreach ($categories as $cat) {
            $out[$cat->categoryId()] = $cat;
            foreach (self::flatten($cat->childCategories()) as $descendant) {
                $out[$descendant->categoryId()] = $descendant;
            }
        }

        return array_values($out);
    }

    /**
     * Resolves root-to-parent category ancestors via Nested Set bounds or `parentCategoryId()` chain.
     *
     * @param list<CategoryNodeInterface> $allCategories
     * @return list<CategoryNodeInterface>
     */
    public static function resolveAncestors(CategoryNodeInterface $target, array $allCategories): array
    {
        $flat = self::flatten($allCategories);
        if ($target->leftBound() > 0 && $target->rightBound() > $target->leftBound()) {
            $nested = array_values(array_filter(
                $flat,
                static fn(CategoryNodeInterface $c): bool => $c->categoryId() !== $target->categoryId()
                    && $c->leftBound() > 0
                    && $c->leftBound() < $target->leftBound()
                    && $c->rightBound() > $target->rightBound()
            ));
            if ($nested !== []) {
                usort(
                    $nested,
                    static fn(CategoryNodeInterface $a, CategoryNodeInterface $b): int =>
                        $a->leftBound() <=> $b->leftBound()
                );
                return $nested;
            }
        }

        $byId = [];
        foreach ($flat as $c) {
            $byId[$c->categoryId()] = $c;
        }
        $chain = [];
        $visited = [$target->categoryId() => true];
        $currId = $target->parentCategoryId();
        while ($currId !== null && isset($byId[$currId]) && !isset($visited[$currId])) {
            $visited[$currId] = true;
            array_unshift($chain, $byId[$currId]);
            $currId = $byId[$currId]->parentCategoryId();
        }

        return $chain;
    }

    /** @param list<CategoryNodeInterface> $allCategories */
    public static function findById(array $allCategories, int $id): ?CategoryNodeInterface
    {
        foreach (self::flatten($allCategories) as $cat) {
            if ($cat->categoryId() === $id) {
                return $cat;
            }
        }

        return null;
    }

    /** @param list<CategoryNodeInterface> $allCategories */
    public static function findBySlugOrId(
        array $allCategories,
        string $slug,
        ?int $id = null
    ): ?CategoryNodeInterface {
        if ($id !== null && $id > 0) {
            return self::findById($allCategories, $id);
        }
        $normSlug = strtolower(trim($slug));
        $matched = null;
        if ($normSlug !== '') {
            foreach (self::flatten($allCategories) as $cat) {
                if (strtolower($cat->categorySlug()) === $normSlug) {
                    $matched = $cat;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * Resolves direct child categories from nested `childCategories()` or a flat `$allCategories` list.
     *
     * @param list<CategoryNodeInterface> $allCategories
     * @return list<CategoryNodeInterface>
     */
    public static function findDirectChildren(CategoryNodeInterface $parent, array $allCategories = []): array
    {
        $nested = $parent->childCategories();
        if ($nested !== []) {
            return $nested;
        }
        $parentId = $parent->categoryId();
        $children = [];
        foreach (self::flatten($allCategories) as $candidate) {
            if ($candidate->categoryId() !== $parentId && $candidate->parentCategoryId() === $parentId) {
                $children[] = $candidate;
            }
        }

        return $children;
    }

    /**
     * Collects `$root` and all descendant category IDs across nested trees, Nested-Set bounds, and `parent_id` chains.
     *
     * @param list<CategoryNodeInterface> $allCategories
     * @return list<int>
     */
    public static function collectSubtreeIds(CategoryNodeInterface $root, array $allCategories = []): array
    {
        $pool = self::flatten([$root, ...$allCategories]);
        $included = [$root->categoryId() => true];
        foreach (self::flatten($root->childCategories()) as $nestedChild) {
            $included[$nestedChild->categoryId()] = true;
        }
        if ($root->leftBound() > 0 && $root->rightBound() > $root->leftBound()) {
            foreach ($pool as $candidate) {
                if (
                    $candidate->leftBound() >= $root->leftBound()
                    && $candidate->rightBound() <= $root->rightBound()
                    && $candidate->leftBound() > 0
                ) {
                    $included[$candidate->categoryId()] = true;
                }
            }
        }
        self::expandParentChainDescendants($pool, $included);

        return array_keys($included);
    }

    /**
     * @param list<CategoryNodeInterface> $pool
     * @param array<int, bool>            $included
     */
    private static function expandParentChainDescendants(array $pool, array &$included): void
    {
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($pool as $candidate) {
                $cid = $candidate->categoryId();
                $pid = $candidate->parentCategoryId();
                if (!isset($included[$cid]) && $pid !== null && isset($included[$pid])) {
                    $included[$cid] = true;
                    $changed = true;
                }
            }
        }
    }

    /** @param list<CategoryNodeInterface> $allCategories */
    public static function findDirectChildBySlug(
        int $parentId,
        string $slug,
        array $allCategories
    ): ?CategoryNodeInterface {
        $normSlug = strtolower(trim($slug));
        foreach (self::flatten($allCategories) as $cat) {
            if ($cat->parentCategoryId() === $parentId && strtolower($cat->categorySlug()) === $normSlug) {
                return $cat;
            }
        }

        return null;
    }

    /**
     * @param list<CategoryNodeInterface> $allCategories
     * @return list<string>
     */
    public static function collectRelativeSlugs(
        CategoryNodeInterface $anchor,
        CategoryNodeInterface $target,
        array $allCategories
    ): array {
        if ($anchor->categoryId() === $target->categoryId()) {
            return [];
        }
        $slugs = [];
        $afterAnchor = false;
        foreach ([...self::resolveAncestors($target, $allCategories), $target] as $node) {
            if ($afterAnchor) {
                $slugs[] = $node->categorySlug();
            } elseif ($node->categoryId() === $anchor->categoryId()) {
                $afterAnchor = true;
            }
        }

        return $slugs;
    }
}
