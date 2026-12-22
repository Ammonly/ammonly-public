<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for an Axis-2 visual UI/UX entry assistant widget assignable to compatible `UITypes`.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface FieldUiWidgetDefinitionInterface
{
    /** Unique lowercase snake_case widget identifier matching Picklist `180` or module-registered value. */
    public function name(): string;

    /** Human-readable English label (translated via i18n catalogs). */
    public function label(): string;

    /**
     * List of canonical `UIType` machine names compatible with this UI/UX widget (`['*']` for universal default).
     *
     * @return list<string>
     */
    public function compatibleUiTypes(): array;
}
