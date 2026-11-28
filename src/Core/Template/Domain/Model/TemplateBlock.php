<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Template Block Value Object for Modular Template Building.
 *
 * Encapsulates block type, 2D grid coordinates (x, y, w, h), customizable properties,
 * nested children, and inline visual styling rules.
 *
 * @package App\Core\Template\Domain\Model
 */
final readonly class TemplateBlock
{
    /**
     * TemplateBlock constructor.
     *
     * @param string                $id       Unique block node ID.
     * @param string                $type     Block type identifier (e.g. brand_header, rich_text).
     * @param int                   $x        Horizontal grid position (0 to 11).
     * @param int                   $y        Vertical grid row coordinate.
     * @param int                   $w        Width in grid columns (1 to 12).
     * @param int                   $h        Height in grid rows.
     * @param array<string, mixed>  $props    Block configuration properties.
     * @param array<int, self>      $children Nested child blocks.
     * @param array<string, string> $styles   Custom styling key-value rules.
     */
    public function __construct(
        public string $id,
        public string $type,
        public int $x = 0,
        public int $y = 0,
        public int $w = 12,
        public int $h = 2,
        public array $props = [],
        public array $children = [],
        public array $styles = []
    ) {
    }

    /**
     * Instantiates TemplateBlock from an associative array.
     *
     * @param array<string, mixed> $data Serialized block dictionary.
     * @return self Populated TemplateBlock instance.
     */
    public static function fromArray(array $data): self
    {
        $id = isset($data['id']) && (string)$data['id'] !== ''
            ? (string)$data['id']
            : 'blk_' . bin2hex(random_bytes(4));
        $type = (string)($data['type'] ?? 'rich_text_box');
        $x = isset($data['x']) ? max(0, (int)$data['x']) : 0;
        $y = isset($data['y']) ? max(0, (int)$data['y']) : 0;
        $w = isset($data['w']) ? max(1, min(12, (int)$data['w'])) : 12;
        $h = isset($data['h']) ? max(1, (int)$data['h']) : 2;
        $props = self::extractArray($data, 'props');
        $styles = self::extractArray($data, 'styles');
        $children = self::extractChildren($data);

        return new self($id, $type, $x, $y, $w, $h, $props, $children, $styles);
    }

    /**
     * @param array<string, mixed> $data
     * @param string               $key
     * @return array<string, mixed>
     */
    private static function extractArray(array $data, string $key): array
    {
        return isset($data[$key]) && is_array($data[$key]) ? $data[$key] : [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, self>
     */
    private static function extractChildren(array $data): array
    {
        if (!isset($data['children']) || !is_array($data['children'])) {
            return [];
        }

        $children = [];
        foreach ($data['children'] as $childData) {
            if (is_array($childData)) {
                $children[] = self::fromArray($childData);
            }
        }

        return $children;
    }

    /**
     * Serializes block into nested array structure for JSON export.
     *
     * @return array<string, mixed> Array representation of the block tree.
     */
    public function toArray(): array
    {
        $serializedChildren = [];
        foreach ($this->children as $child) {
            $serializedChildren[] = $child->toArray();
        }

        return [
            'id'       => $this->id,
            'type'     => $this->type,
            'x'        => $this->x,
            'y'        => $this->y,
            'w'        => $this->w,
            'h'        => $this->h,
            'props'    => $this->props,
            'children' => $serializedChildren,
            'styles'   => $this->styles,
        ];
    }
}
