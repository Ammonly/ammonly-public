<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Email Template Block Domain Model.
 *
 * Encapsulates an individual email structural component (heading, paragraph, CTA button,
 * divider, callout box, etc.) designed strictly for HTML email client rendering.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class EmailBlock
{
    /**
     * EmailBlock constructor.
     *
     * @param string                $id       Unique block node identifier (e.g. blk_e1a2b3).
     * @param string                $type     Email-specific block type (starts with email_).
     * @param int                   $sort     Sort order index in canvas.
     * @param array<string, mixed>  $props    Custom block properties (colors, text, links).
     * @param array<int, self>      $children Nested child blocks (e.g. columns).
     * @param array<string, string> $styles   Direct CSS rule overrides for email inliner.
     */
    public function __construct(
        public string $id,
        public string $type,
        public int $sort = 0,
        public array $props = [],
        public array $children = [],
        public array $styles = []
    ) {
    }

    /**
     * Instantiates EmailBlock from array representation.
     *
     * @param array<string, mixed> $data Serialized block dictionary.
     * @return self Populated EmailBlock instance.
     */
    public static function fromArray(array $data): self
    {
        $rawId = (string) ($data['id'] ?? '');
        $id = $rawId !== '' ? $rawId : 'eml_' . bin2hex(random_bytes(4));

        $rawType = (string) ($data['type'] ?? 'email_paragraph');
        $type = str_starts_with($rawType, 'email_') ? $rawType : 'email_' . $rawType;

        $sort = (int) ($data['sort'] ?? 0);
        $props = is_array($data['props'] ?? null) ? $data['props'] : [];
        $styles = is_array($data['styles'] ?? null) ? $data['styles'] : [];
        $children = self::parseChildren($data['children'] ?? null);

        return new self($id, $type, $sort, $props, $children, $styles);
    }

    /**
     * @return array<int, self>
     */
    private static function parseChildren(mixed $rawChildren): array
    {
        if (!is_array($rawChildren)) {
            return [];
        }

        $children = [];
        foreach ($rawChildren as $childData) {
            if (is_array($childData)) {
                $children[] = self::fromArray($childData);
            }
        }

        return $children;
    }

    /**
     * Serializes block to associative array.
     *
     * @return array<string, mixed> Serialized block tree.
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
            'sort'     => $this->sort,
            'props'    => $this->props,
            'children' => $serializedChildren,
            'styles'   => $this->styles,
        ];
    }
}
