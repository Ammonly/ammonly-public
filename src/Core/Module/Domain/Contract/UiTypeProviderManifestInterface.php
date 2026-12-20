<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Optional manifest contract for modules that register custom UiTypes upon installation.
 *
 * UiTypes are identified strictly by their unique machine `name` (never by numeric IDs).
 *
 * @package App\Core\Module\Domain\Contract
 */
interface UiTypeProviderManifestInterface
{
    /**
     * Returns declarative UiType definitions keyed by unique machine name.
     *
     * @return array<string, array{
     *     label: string,
     *     category?: string,
     *     db_type?: string,
     *     icon_class?: string|null,
     *     example?: string|null,
     *     description?: string|null,
     *     form_render_path?: string|null,
     *     search_render_path?: string|null,
     *     is_searchable_type?: bool,
     *     supports_placeholder?: bool
     * }>
     */
    public function getUiTypes(): array;
}
