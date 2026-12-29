<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\PageNodeInterface;
use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use DateTimeImmutable;

/**
 * Domain entity representing an informational, blog, or policy CMS article.
 *
 * @package App\Modules\Cms\Start\Pages\Domain\Model
 */
final readonly class CmsPage implements PageNodeInterface
{
    private const ALLOWED_TITLE_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const ALLOWED_INTRO_MODES = ['both', 'list_only', 'article_only', 'hidden'];
    private const ALLOWED_INTRO_TAGS = ['callout', 'p_lead', 'blockquote', 'h2_lead'];
    private const ALLOWED_INFO_POSITIONS = ['above', 'below', 'both', 'hidden'];
    private const ALLOWED_SIDEBAR_POSITIONS = ['default', 'left', 'right', 'both', 'none'];

    public string $content;
    public string $titleTag;
    public ?string $iconClass;

    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        string $content,
        public ?string $excerpt = null,
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public bool $isActive = true,
        public int $sortOrder = 0,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public ?int $categoryId = null,
        public string $languageCode = '*',
        public ?string $associationKey = null,
        public ?int $templateId = null,
        public string $viewAccess = 'guest',
        public ?string $imageUrl = null,
        public ?string $authorName = null,
        public int $hits = 0,
        public int $version = 1,
        public bool $isFeatured = false,
        public int $featuredOrder = 0,
        public ?string $featuredUp = null,
        public ?string $featuredDown = null,
        public ?string $publishUp = null,
        public ?string $publishDown = null,
        public string $schemaType = 'Article',
        public int $owner = 1,
        public ?string $coOwners = null,
        public ?string $subtitle = null,
        string $titleTag = 'h1',
        public string $introDisplayMode = 'both',
        public string $introTag = 'callout',
        public string $infoBlockPosition = 'above',
        public bool $showToc = false,
        public string $sidebarPosition = 'default',
        public ?string $imageAlt = null,
        public string $metaRobots = 'index, follow',
        public ?string $canonicalUrl = null,
        public ?string $layoutConfigJson = null,
        bool $alreadySanitized = false,
        public ?string $tags = null,
        ?string $iconClass = null,
        public ?string $displayOptionsJson = null,
        public ?string $allowedProfileIds = null,
        public ?string $allowedAccessIds = null,
        public ?string $formSchemaJson = null,
    ) {
        $this->content = $alreadySanitized ? $content : HtmlSanitizerService::sanitizeRichText($content);
        $this->titleTag = self::allowedChoice($titleTag, self::ALLOWED_TITLE_TAGS, 'h1');
        $sanIcon = MenuPresentationParamsDto::sanitizeIconClass($iconClass);
        $this->iconClass = $sanIcon !== '' ? $sanIcon : null;
    }

    public function withProcessedContent(string $processedHtml): self
    {
        return new self(
            $this->id, $this->title, $this->slug, $processedHtml, $this->excerpt, $this->metaTitle,
            $this->metaDescription, $this->isActive, $this->sortOrder, $this->createdAt, $this->updatedAt,
            $this->categoryId, $this->languageCode, $this->associationKey, $this->templateId, $this->viewAccess,
            $this->imageUrl, $this->authorName, $this->hits, $this->version, $this->isFeatured, $this->featuredOrder,
            $this->featuredUp, $this->featuredDown, $this->publishUp, $this->publishDown, $this->schemaType,
            $this->owner, $this->coOwners, $this->subtitle, $this->titleTag, $this->introDisplayMode,
            $this->introTag, $this->infoBlockPosition, $this->showToc, $this->sidebarPosition, $this->imageAlt,
            $this->metaRobots, $this->canonicalUrl, $this->layoutConfigJson, true, $this->tags, $this->iconClass,
            $this->displayOptionsJson, $this->allowedProfileIds, $this->allowedAccessIds, $this->formSchemaJson
        );
    }

    /**
     * Hydrates a CmsPage instance from a database row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $specialAccess = isset($row['special_access']) ? (int) $row['special_access'] : 1;
        $isActive = array_key_exists('is_active', $row)
            ? ((bool) $row['is_active'] && $specialAccess === 1)
            : ($specialAccess === 1);

        return new self(
            id: (int) ($row['id'] ?? 0),
            title: (string) ($row['title'] ?? ''),
            slug: (string) ($row['slug'] ?? ''),
            content: HtmlSanitizerService::sanitizeRichText((string) ($row['content'] ?? '')),
            excerpt: self::nullableString($row['excerpt'] ?? null),
            metaTitle: self::nullableString($row['meta_title'] ?? null),
            metaDescription: self::nullableString($row['meta_description'] ?? null),
            isActive: $isActive,
            sortOrder: (int) ($row['sort_order'] ?? 0),
            createdAt: self::nullableString($row['created_at'] ?? null),
            updatedAt: self::nullableString($row['updated_at'] ?? null),
            categoryId: self::positiveIntOrNull($row['category_id'] ?? null),
            languageCode: self::nullableString($row['language_code'] ?? null) ?? '*',
            associationKey: self::nullableString($row['association_key'] ?? null),
            templateId: self::positiveIntOrNull($row['template_id'] ?? null),
            viewAccess: self::nullableString($row['view_access'] ?? null) ?? 'guest',
            imageUrl: self::nullableString($row['image_url'] ?? null),
            authorName: self::nullableString($row['author_name'] ?? null),
            hits: (int) ($row['hits'] ?? 0),
            version: max(1, (int) ($row['version'] ?? 1)),
            isFeatured: (bool) ($row['is_featured'] ?? false),
            featuredOrder: (int) ($row['featured_order'] ?? 0),
            featuredUp: self::nullableString($row['featured_up'] ?? null),
            featuredDown: self::nullableString($row['featured_down'] ?? null),
            publishUp: self::nullableString($row['publish_up'] ?? null),
            publishDown: self::nullableString($row['publish_down'] ?? null),
            schemaType: self::nullableString($row['schema_type'] ?? null) ?? 'Article',
            owner: (int) ($row['owner'] ?? 1),
            coOwners: self::nullableString($row['co_owners'] ?? null),
            subtitle: self::nullableString($row['subtitle'] ?? null),
            titleTag: self::allowedChoice($row['title_tag'] ?? 'h1', self::ALLOWED_TITLE_TAGS, 'h1'),
            introDisplayMode: self::allowedChoice(
                $row['intro_display_mode'] ?? 'both', self::ALLOWED_INTRO_MODES, 'both'
            ),
            introTag: self::allowedChoice($row['intro_tag'] ?? 'callout', self::ALLOWED_INTRO_TAGS, 'callout'),
            infoBlockPosition: self::allowedChoice(
                $row['info_block_position'] ?? 'above', self::ALLOWED_INFO_POSITIONS, 'above'
            ),
            showToc: !empty($row['show_toc']),
            sidebarPosition: self::allowedChoice(
                $row['sidebar_position'] ?? 'default', self::ALLOWED_SIDEBAR_POSITIONS, 'default'
            ),
            imageAlt: self::nullableString($row['image_alt'] ?? null),
            metaRobots: self::nullableString($row['meta_robots'] ?? null) ?? 'index, follow',
            canonicalUrl: self::nullableString($row['canonical_url'] ?? null),
            layoutConfigJson: self::nullableString($row['layout_config_json'] ?? null),
            alreadySanitized: true,
            tags: self::nullableString($row['tags'] ?? null),
            iconClass: self::nullableString($row['icon_class'] ?? null),
            displayOptionsJson: self::nullableString($row['display_options_json'] ?? null),
            allowedProfileIds: self::nullableString($row['allowed_profile_ids'] ?? null),
            allowedAccessIds: self::nullableString($row['allowed_access_ids'] ?? null),
            formSchemaJson: self::nullableString($row['form_schema_json'] ?? null),
        );
    }

    public function isCurrentlyPublished(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isActive) {
            return false;
        }

        return $this->isWithinWindow($this->publishUp, $this->publishDown, $now ?? new DateTimeImmutable());
    }

    public function isCurrentlyFeatured(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isFeatured || !$this->isCurrentlyPublished($now)) {
            return false;
        }

        return $this->isWithinWindow($this->featuredUp, $this->featuredDown, $now ?? new DateTimeImmutable());
    }

    public function shouldShowIntroInArticle(): bool
    {
        return $this->excerpt !== null
            && $this->excerpt !== ''
            && in_array($this->introDisplayMode, ['both', 'article_only'], true);
    }

    public function shouldShowIntroInList(): bool
    {
        return $this->excerpt !== null
            && $this->excerpt !== ''
            && in_array($this->introDisplayMode, ['both', 'list_only'], true);
    }

    public function effectiveSidebarPosition(string $fallback = 'left'): string
    {
        return $this->sidebarPosition !== 'default' ? $this->sidebarPosition : $fallback;
    }

    public function pageId(): int { return $this->id; }
    public function pageSlug(): string { return $this->slug; }
    public function pageTitle(): string { return $this->title; }
    public function pageExcerpt(): ?string { return $this->excerpt; }
    public function pageContent(): string { return $this->content; }
    public function pageCategoryId(): ?int { return $this->categoryId; }
    public function pageLanguageCode(): string { return $this->languageCode; }
    public function pageViewAccess(): string { return $this->viewAccess; }
    public function pageTemplateId(): ?int { return $this->templateId; }
    public function pageMetaTitle(): ?string { return $this->metaTitle; }
    public function pageMetaDescription(): ?string { return $this->metaDescription; }
    public function pageMetaRobots(): string { return $this->metaRobots; }
    public function pageCanonicalUrl(): ?string { return $this->canonicalUrl; }
    public function pageSchemaType(): string { return $this->schemaType; }
    public function pageAuthorName(): ?string { return $this->authorName; }
    public function pageImageUrl(): ?string { return $this->imageUrl; }
    public function pagePublishUp(): ?string { return $this->publishUp; }
    public function pageCreatedAt(): ?string { return $this->createdAt; }
    public function pageUpdatedAt(): ?string { return $this->updatedAt; }
    public function pageIconClass(): ?string { return $this->iconClass; }
    public function pageIntroDisplayMode(): string { return $this->introDisplayMode; }
    public function pageIntroTag(): string { return $this->introTag; }
    public function pageInfoBlockPosition(): string { return $this->infoBlockPosition; }
    public function pageHits(): int { return $this->hits; }
    public function pageDisplayOptionsJson(): ?string { return $this->displayOptionsJson; }

    /** @return list<string> */
    public function pageTags(): array
    {
        if ($this->tags === null || trim($this->tags) === '') {
            return [];
        }
        $trimmed = trim($this->tags);
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $rawList = json_decode($trimmed, true);
        } else {
            $rawList = preg_split('/[,;]+/', $trimmed);
        }
        $seen = [];
        $out = [];
        foreach (is_array($rawList) ? $rawList : [] as $item) {
            $clean = is_scalar($item) ? trim(strip_tags((string) $item)) : '';
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = mb_substr($clean, 0, 64, 'UTF-8');
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toAccessRow(): array
    {
        return $this->toArray();
    }

    /**
     * Public detail projection stripping internal ownership (`owner`, `co_owners`) and `view_access`.
     *
     * @return array<string, mixed>
     */
    public function toPublicDetailArray(): array
    {
        $row = $this->toArray();
        unset(
            $row['owner'], $row['co_owners'], $row['view_access'],
            $row['allowed_profile_ids'], $row['allowed_access_ids'], $row['form_schema_json']
        );

        return $row;
    }

    /**
     * Public list summary projection stripping full HTML `content` as well as `owner`, `co_owners`, and `view_access`.
     *
     * @return array<string, mixed>
     */
    public function toPublicSummaryArray(): array
    {
        $row = $this->toPublicDetailArray();
        unset($row['content']);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'title'               => $this->title,
            'subtitle'            => $this->subtitle,
            'slug'                => $this->slug,
            'content'             => $this->content,
            'excerpt'             => $this->excerpt,
            'meta_title'          => $this->metaTitle,
            'meta_description'    => $this->metaDescription,
            'meta_robots'         => $this->metaRobots,
            'canonical_url'       => $this->canonicalUrl,
            'is_active'           => $this->isActive,
            'sort_order'          => $this->sortOrder,
            'created_at'          => $this->createdAt,
            'updated_at'          => $this->updatedAt,
            'category_id'         => $this->categoryId,
            'language_code'       => $this->languageCode,
            'association_key'     => $this->associationKey,
            'template_id'         => $this->templateId,
            'sidebar_position'    => $this->sidebarPosition,
            'view_access'         => $this->viewAccess,
            'title_tag'           => $this->titleTag,
            'intro_display_mode'  => $this->introDisplayMode,
            'intro_tag'           => $this->introTag,
            'info_block_position' => $this->infoBlockPosition,
            'show_toc'            => $this->showToc,
            'image_url'            => $this->imageUrl,
            'image_alt'            => $this->imageAlt,
            'icon_class'           => $this->iconClass,
            'author_name'          => $this->authorName,
            'hits'                 => $this->hits,
            'version'              => $this->version,
            'is_featured'          => $this->isFeatured,
            'featured_order'       => $this->featuredOrder,
            'featured_up'          => $this->featuredUp,
            'featured_down'        => $this->featuredDown,
            'publish_up'           => $this->publishUp,
            'publish_down'         => $this->publishDown,
            'schema_type'          => $this->schemaType,
            'layout_config_json'   => $this->layoutConfigJson,
            'display_options_json' => $this->displayOptionsJson,
            'form_schema_json'     => $this->formSchemaJson,
            'tags'                 => $this->tags,
            'owner'                => $this->owner,
            'co_owners'            => $this->coOwners,
            'allowed_profile_ids'  => $this->allowedProfileIds,
            'allowed_access_ids'   => $this->allowedAccessIds,
        ];
    }

    private function isWithinWindow(?string $start, ?string $end, DateTimeImmutable $ref): bool
    {
        if ($start !== null && strtotime($start) !== false && $ref < new DateTimeImmutable($start)) {
            return false;
        }

        if ($end !== null && strtotime($end) !== false && $ref > new DateTimeImmutable($end)) {
            return false;
        }

        return true;
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        $intVal = (int) ($value ?? 0);
        return $intVal > 0 ? $intVal : null;
    }

    /**
     * @param list<string> $allowed
     */
    private static function allowedChoice(mixed $value, array $allowed, string $default): string
    {
        $clean = strtolower(trim((string) ($value ?? '')));
        return in_array($clean, $allowed, true) ? $clean : $default;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed !== '' ? $trimmed : null;
    }
}
