<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing the field slot and layout configuration of the Business Cards (`cards`) view.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class CardViewConfig
{
    public const string DENSITY_COMPACT = 'compact';
    public const string DENSITY_STANDARD = 'standard';
    public const string DENSITY_COMFORTABLE = 'comfortable';
    public const string DISABLED_SENTINEL = 'none';

    /** @var list<string> */
    public const array ALLOWED_DENSITIES = [
        self::DENSITY_COMPACT,
        self::DENSITY_STANDARD,
        self::DENSITY_COMFORTABLE,
    ];

    public const int MAX_TITLE_FIELDS = 2;
    public const int MAX_BODY_FIELDS = 12;

    /**
     * @param list<string> $titleFields Ordered primary heading field keys (1..2 fields).
     * @param list<string> $bodyFields  Ordered detail field keys rendered inside the card body (0..12 fields).
     */
    public function __construct(
        public ?string $avatarField = null,
        public array   $titleFields = [],
        public ?string $subtitleField = null,
        public ?string $badgeField = null,
        public array   $bodyFields = [],
        public string  $density = self::DENSITY_STANDARD,
        public bool    $showLabels = false,
        public bool    $hideEmpty = true,
        public bool    $showQuickActions = true,
    ) {
    }

    /**
     * Hydrates a normalized CardViewConfig from an untrusted/decoded associative array.
     *
     * @param array<string, mixed> $data Raw configuration map.
     */
    public static function fromArray(array $data): self
    {
        $densityCandidate = is_string($data['density'] ?? null) ? strtolower(trim($data['density'])) : '';
        $density = in_array($densityCandidate, self::ALLOWED_DENSITIES, true)
            ? $densityCandidate
            : self::DENSITY_STANDARD;

        $titleRaw = $data['title_fields'] ?? [];
        if (is_string($titleRaw) && trim($titleRaw) !== '') {
            $titleRaw = [trim($titleRaw)];
        }

        return new self(
            avatarField:      self::normalizeSlot($data['avatar_field'] ?? null),
            titleFields:      self::normalizeFieldList(is_array($titleRaw) ? $titleRaw : [], self::MAX_TITLE_FIELDS),
            subtitleField:    self::normalizeSlot($data['subtitle_field'] ?? null),
            badgeField:       self::normalizeSlot($data['badge_field'] ?? null),
            bodyFields:       self::normalizeFieldList(
                is_array($data['body_fields'] ?? null) ? $data['body_fields'] : [],
                self::MAX_BODY_FIELDS
            ),
            density:          $density,
            showLabels:       isset($data['show_labels']) ? (bool) $data['show_labels'] : false,
            hideEmpty:        array_key_exists('hide_empty', $data) ? (bool) $data['hide_empty'] : true,
            showQuickActions: array_key_exists('show_quick_actions', $data)
                ? (bool) $data['show_quick_actions']
                : true,
        );
    }

    /**
     * Serializes configuration to JSON-ready snake_case payload.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'avatar_field'       => $this->avatarField,
            'title_fields'       => $this->titleFields,
            'subtitle_field'     => $this->subtitleField,
            'badge_field'        => $this->badgeField,
            'body_fields'        => $this->bodyFields,
            'density'            => $this->density,
            'show_labels'        => $this->showLabels,
            'hide_empty'         => $this->hideEmpty,
            'show_quick_actions' => $this->showQuickActions,
        ];
    }

    /**
     * Returns all distinct real field keys referenced across card slots (excluding 'none').
     *
     * @return list<string>
     */
    public function getAllFieldKeys(): array
    {
        $candidates = array_merge(
            [$this->avatarField],
            $this->titleFields,
            [$this->subtitleField, $this->badgeField],
            $this->bodyFields
        );

        $keys = [];
        foreach ($candidates as $key) {
            if (is_string($key) && $key !== '' && $key !== self::DISABLED_SENTINEL) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * Filters all configured slots against a map of permitted field keys (`field_key => true`).
     *
     * @param array<string, bool> $permittedMap Allowed readable field keys for the active actor.
     */
    #[\NoDiscard]
    public function filterPermitted(array $permittedMap): self
    {
        $filterOptional = static function (?string $slot) use ($permittedMap): ?string {
            if ($slot === null) {
                return null;
            }
            if ($slot === self::DISABLED_SENTINEL) {
                return self::DISABLED_SENTINEL;
            }

            return isset($permittedMap[$slot]) ? $slot : null;
        };

        $titleFields = array_values(array_filter(
            $this->titleFields,
            static fn(string $k): bool => isset($permittedMap[$k])
        ));
        $bodyFields = array_values(array_filter(
            $this->bodyFields,
            static fn(string $k): bool => isset($permittedMap[$k])
        ));

        return new self(
            avatarField:      $filterOptional($this->avatarField),
            titleFields:      array_slice($titleFields, 0, self::MAX_TITLE_FIELDS),
            subtitleField:    $filterOptional($this->subtitleField),
            badgeField:       $filterOptional($this->badgeField),
            bodyFields:       array_slice($bodyFields, 0, self::MAX_BODY_FIELDS),
            density:          $this->density,
            showLabels:       $this->showLabels,
            hideEmpty:        $this->hideEmpty,
            showQuickActions: $this->showQuickActions,
        );
    }

    private static function normalizeSlot(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return ($trimmed !== '' && strlen($trimmed) <= 64 && preg_match('/^\w+$/', $trimmed) === 1)
            ? $trimmed
            : null;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function normalizeFieldList(array $items, int $limit): array
    {
        $clean = [];
        foreach ($items as $item) {
            $slot = self::normalizeSlot($item);
            if ($slot !== null && $slot !== self::DISABLED_SENTINEL && !isset($clean[$slot])) {
                $clean[$slot] = true;
                if (count($clean) >= $limit) {
                    break;
                }
            }
        }

        return array_keys($clean);
    }
}
