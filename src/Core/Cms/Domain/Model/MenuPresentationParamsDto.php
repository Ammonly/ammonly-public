<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing validated CMS presentation parameters
 * stored in `params_json` on a menu item (`*_core_menu_records`).
 */
final readonly class MenuPresentationParamsDto
{
    public const array ALLOWED_CARD_STYLES = ['editorial', 'compact', 'bento', 'vcard'];
    public const array ALLOWED_SEARCH_SCOPES = ['all', 'blog', 'knowledge_base', 'catalog'];

    public int $leadingCount;
    public int $introCount;
    public int $linksCount;
    public int $columns;
    public ?int $subcategoryColumns;
    public string $cardStyle;
    public string $searchScope;

    public function __construct(
        int $leadingCount = 0,
        int $introCount = 8,
        int $linksCount = 4,
        int $columns = 2,
        string $cardStyle = 'editorial',
        public bool $showAuthor = true,
        public bool $showReadingTime = true,
        public bool $showPublishDate = true,
        public bool $showTags = true,
        public bool $showExcerpt = true,
        public bool $showSubcategories = true,
        public bool $showSearchBar = true,
        string $searchScope = 'all',
        public ?string $tagFilter = null,
        public ?string $contactEmail = null,
        public ?string $contactPhone = null,
        public ?string $contactAddress = null,
        public ?string $openingHours = null,
        public ?string $departmentRole = null,
        public ?string $companyTaxId = null,
        public bool $showContactForm = true,
        public bool $enableVcard = true,
        ?int $subcategoryColumns = null,
    ) {
        $this->leadingCount = max(0, min(5, $leadingCount));
        $this->introCount = max(1, min(48, $introCount));
        $this->linksCount = max(0, min(20, $linksCount));
        $this->columns = max(1, min(4, $columns));
        $this->subcategoryColumns = $subcategoryColumns !== null ? max(1, min(4, $subcategoryColumns)) : null;
        $normStyle = strtolower(trim($cardStyle));
        $this->cardStyle = in_array($normStyle, self::ALLOWED_CARD_STYLES, true) ? $normStyle : 'editorial';
        $normScope = strtolower(trim($searchScope));
        $this->searchScope = in_array($normScope, self::ALLOWED_SEARCH_SCOPES, true) ? $normScope : 'all';
    }

    /**
     * @param array<string, mixed>|string|null $rawParams
     * @param array<string, mixed>             $styleConfigFallback
     */
    public static function fromMixed(
        array|string|null $rawParams,
        array $styleConfigFallback = [],
        ?int $categoryLeadFallback = null,
        ?int $categoryColumnsFallback = null,
    ): self {
        $map = self::decodeMap($rawParams);
        $leadDefault = $categoryLeadFallback ?? (int) ($styleConfigFallback['leading_count'] ?? 0);
        $colsDefault = $categoryColumnsFallback ?? (int) ($styleConfigFallback['columns'] ?? 2);

        return new self(
            leadingCount: self::intVal($map, 'leading_count', $leadDefault),
            introCount: self::intVal($map, 'intro_count', (int) ($styleConfigFallback['intro_count'] ?? 8)),
            linksCount: self::intVal($map, 'links_count', (int) ($styleConfigFallback['links_count'] ?? 4)),
            columns: self::intVal($map, 'columns', $colsDefault > 0 ? $colsDefault : 2),
            cardStyle: self::strVal($map, 'card_style') ?? (string) ($styleConfigFallback['card_style'] ?? 'editorial'),
            showAuthor: self::boolVal($map, 'show_author', (bool) ($styleConfigFallback['show_author'] ?? true)),
            showReadingTime: self::boolVal(
                $map,
                'show_reading_time',
                (bool) ($styleConfigFallback['show_reading_time'] ?? true)
            ),
            showPublishDate: self::boolVal(
                $map,
                'show_publish_date',
                (bool) ($styleConfigFallback['show_publish_date'] ?? true)
            ),
            showTags: self::boolVal($map, 'show_tags', (bool) ($styleConfigFallback['show_tags'] ?? true)),
            showExcerpt: self::boolVal($map, 'show_excerpt', (bool) ($styleConfigFallback['show_excerpt'] ?? true)),
            showSubcategories: self::boolVal(
                $map,
                'show_subcategories',
                (bool) ($styleConfigFallback['show_subcategories'] ?? true)
            ),
            showSearchBar: self::boolVal(
                $map,
                'show_search_bar',
                (bool) ($styleConfigFallback['show_search_bar'] ?? true)
            ),
            searchScope: self::strVal($map, 'search_scope') ?? 'all',
            tagFilter: self::strVal($map, 'tag_filter'),
            contactEmail: self::strVal($map, 'contact_email'),
            contactPhone: self::strVal($map, 'contact_phone'),
            contactAddress: self::strVal($map, 'contact_address'),
            openingHours: self::strVal($map, 'opening_hours'),
            departmentRole: self::strVal($map, 'department_role'),
            companyTaxId: self::strVal($map, 'company_tax_id'),
            showContactForm: self::boolVal(
                $map,
                'show_contact_form',
                (bool) ($styleConfigFallback['show_contact_form'] ?? true)
            ),
            enableVcard: self::boolVal($map, 'enable_vcard', true),
            subcategoryColumns: self::nullableIntVal($map, 'subcategory_columns'),
        );
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'leading_count'      => $this->leadingCount,
            'intro_count'        => $this->introCount,
            'links_count'        => $this->linksCount,
            'columns'            => $this->columns,
            ...($this->subcategoryColumns !== null ? ['subcategory_columns' => $this->subcategoryColumns] : []),
            'card_style'         => $this->cardStyle,
            'show_author'        => $this->showAuthor,
            'show_reading_time'  => $this->showReadingTime,
            'show_publish_date'  => $this->showPublishDate,
            'show_tags'          => $this->showTags,
            'show_excerpt'       => $this->showExcerpt,
            'show_subcategories' => $this->showSubcategories,
            'show_search_bar'    => $this->showSearchBar,
            'search_scope'       => $this->searchScope,
            'tag_filter'         => $this->tagFilter,
            'contact_email'      => $this->contactEmail,
            'contact_phone'      => $this->contactPhone,
            'contact_address'    => $this->contactAddress,
            'opening_hours'      => $this->openingHours,
            'department_role'    => $this->departmentRole,
            'company_tax_id'     => $this->companyTaxId,
            'show_contact_form'  => $this->showContactForm,
            'enable_vcard'       => $this->enableVcard,
        ];
    }

    /** @return array<string, mixed> */
    public static function parseRawMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> */
    private static function decodeMap(array|string|null $raw): array
    {
        return self::parseRawMap($raw);
    }

    /** @param array<string, mixed> $map */
    private static function nullableIntVal(array $map, string $key): ?int
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return null;
        }

        return is_numeric($map[$key]) ? (int) $map[$key] : null;
    }

    /** @param array<string, mixed> $map */
    private static function intVal(array $map, string $key, int $default): int
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return $default;
        }

        return is_numeric($map[$key]) ? (int) $map[$key] : $default;
    }

    /** @param array<string, mixed> $map */
    private static function boolVal(array $map, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $map) || $map[$key] === null || $map[$key] === '') {
            return $default;
        }
        if (is_bool($map[$key])) {
            return $map[$key];
        }
        $str = strtolower(trim((string) $map[$key]));

        return !in_array($str, ['0', 'false', 'no', 'off'], true);
    }

    /** @param array<string, mixed> $map */
    private static function strVal(array $map, string $key): ?string
    {
        if (!isset($map[$key]) || !is_scalar($map[$key])) {
            return null;
        }
        $clean = trim(strip_tags((string) $map[$key]));

        return $clean !== '' ? mb_substr($clean, 0, 255, 'UTF-8') : null;
    }
}
