<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\CategoryNodeInterface;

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
