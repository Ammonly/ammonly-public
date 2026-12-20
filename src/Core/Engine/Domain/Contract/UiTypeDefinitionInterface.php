<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Unified declarative and runtime contract for a platform or module-provided UiType.
 *
 * Every UiType (built-in or contributed by a module) is addressed strictly by its unique
 * machine `name` rather than hardcoded numeric IDs.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface UiTypeDefinitionInterface
{
    /** Unique machine name matching `core_uitype_records.name` (e.g. `barcode_ean13`). */
    public function name(): string;

    /** Default physical SQL column type used when provisioning the UiType (e.g. `VARCHAR(255)`). */
    public function defaultSqlType(): string;

    /** Optional value transformer used across HTTP CRUD, CLI imports, and queue workers. */
    public function transformer(): ?object;

    /** Optional server-side CRUD validator invoked by `UiTypeValidator`. */
    public function validator(): ?UiTypeValueValidatorInterface;

    /** Optional import validator/normalizer invoked by `UiTypeImportValidator`. */
    public function importValidator(): ?UiTypeImportValueValidatorInterface;

    /** Optional trusted Twig template path for form/detail rendering. */
    public function formTemplate(): ?string;

    /** Optional trusted Twig template path for search/filter rendering. */
    public function searchTemplate(): ?string;

    /** Optional DataGrid JS renderer key. */
    public function gridRendererKey(): ?string;
}
