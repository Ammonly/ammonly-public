<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic domain contract representing a CMS or Knowledge Base article/page node.
 */
interface PageNodeInterface
{
    public function pageId(): int;

    public function pageSlug(): string;

    public function pageTitle(): string;

    public function pageExcerpt(): ?string;

    public function pageContent(): string;

    public function pageCategoryId(): ?int;

    public function pageLanguageCode(): string;

    public function pageViewAccess(): string;

    public function pageTemplateId(): ?int;

    public function pageMetaTitle(): ?string;

    public function pageMetaDescription(): ?string;

    public function pageMetaRobots(): string;

    public function pageCanonicalUrl(): ?string;

    public function pageSchemaType(): string;

    public function pageAuthorName(): ?string;

    public function pageImageUrl(): ?string;

    public function pagePublishUp(): ?string;

    public function pageCreatedAt(): ?string;

    public function pageUpdatedAt(): ?string;

    public function pageIconClass(): ?string;

    public function pageIntroDisplayMode(): string;

    public function pageIntroTag(): string;

    public function pageInfoBlockPosition(): string;

    public function pageHits(): int;

    public function pageDisplayOptionsJson(): ?string;

    public function shouldShowIntroInList(): bool;

    /** @return list<string> */
    public function pageTags(): array;

    public function effectiveSidebarPosition(string $fallback = 'left'): string;

    public function withProcessedContent(string $processedHtml): self;

    /** @return array<string, mixed> */
    public function toAccessRow(): array;
}
