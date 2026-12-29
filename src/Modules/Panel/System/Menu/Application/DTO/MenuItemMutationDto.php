<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for creating and updating navigation menu items (`POST / PUT /api/v1/menu/items`).
 *
 * Whitelists allowed menu persistence attributes and enforces field type/bound invariants via
 * `RequestValidationService` while preserving partial-patch semantics on `PUT` updates.
 */
final readonly class MenuItemMutationDto
{
    /** @var list<string> Whitelisted persistence keys accepted from untrusted HTTP payloads. */
    public const array ALLOWED_PAYLOAD_KEYS = [
        'parent_id', 'target_tier_id', 'menu_location', 'language_code', 'association_key',
        'is_home', 'view_access', 'sort_mode', 'module_name', 'name', 'type', 'target_type',
        'target_entity_id', 'template_id', 'cms_theme_id', 'sidebar_position',
        'page_heading', 'show_page_heading', 'page_heading_tag', 'show_in_menu',
        'open_in_new_tab', 'meta_title', 'meta_description', 'meta_robots', 'label',
        'route_url', 'icon_class', 'params_json', 'sort_order', 'is_active', 'special_access',
    ];

    public function __construct(
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $label = null,
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $name = null,
        #[Number(min: 1, max: 4, skipOnEmpty: true)]
        public ?int $targetTierId = null,
        #[Number(min: 0, max: 2147483647, skipOnEmpty: true)]
        public ?int $parentId = null,
        #[In(['header', 'group', 'view', 'divider', 'separator'], skipOnEmpty: true)]
        public ?string $type = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $menuLocation = null,
        #[Length(max: 12, skipOnEmpty: true)]
        public ?string $languageCode = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $associationKey = null,
        #[In(['guest', 'guest_only', 'public', 'private'], skipOnEmpty: true)]
        public ?string $viewAccess = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $sortMode = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $moduleName = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $targetType = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $routeUrl = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $iconClass = null,
        #[In(['default', 'left', 'right', 'both', 'none'], skipOnEmpty: true)]
        public ?string $sidebarPosition = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $pageHeading = null,
        #[In(['h1', 'h2', 'h3', 'div', 'hidden'], skipOnEmpty: true)]
        public ?string $pageHeadingTag = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $metaTitle = null,
        #[Length(max: 2000, skipOnEmpty: true)]
        public ?string $metaDescription = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $metaRobots = null,
        #[Number(min: -100000, max: 100000, skipOnEmpty: true)]
        public ?int $sortOrder = null,
        #[Number(min: 0, max: 3, skipOnEmpty: true)]
        public ?int $specialAccess = null,
    ) {
    }

    /**
     * Returns only whitelisted keys explicitly present in the sanitized request body (zero mass assignment).
     *
     * @param array<string, mixed> $sanitizedBody
     * @return array<string, mixed>
     */
    public function filterProvidedPayload(array $sanitizedBody): array
    {
        $filtered = [];
        foreach (self::ALLOWED_PAYLOAD_KEYS as $key) {
            if (array_key_exists($key, $sanitizedBody)) {
                $filtered[$key] = $sanitizedBody[$key];
            }
        }

        return $filtered;
    }
}
