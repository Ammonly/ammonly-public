<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * UiType Transformer Interface.
 *
 * Contract for all UiType transformers in the Metadata-Driven Data Engine.
 * Each transformer handles one specific UiType and knows how to:
 * - Convert a raw database value to a safe display string (transformRead)
 * - Convert HTTP user input to a SQL-safe typed value (transformWrite)
 *
 * @package App\Core\Engine\Application\Transformer
 */
interface UiTypeTransformerInterface
{
    /**
     * Checks whether this transformer handles the given UiType name.
     *
     * @param string $uitypeName The UiType machine name to check.
     * @return bool True if this transformer can handle the given type.
     */
    public function supports(string $uitypeName): bool;

    /**
     * Transforms a raw database value to a HTML-safe display string.
     *
     * Called during grid rendering to convert raw DB values into safe,
     * formatted strings suitable for display in HTML table cells.
     * MUST NOT output raw HTML unless the transformer is of display type.
     *
     * @param mixed         $rawValue Raw value from the database query result.
     * @param FieldMetadata $field    Field metadata providing context and options.
     * @return string HTML-safe display string for rendering.
     */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string;

    /**
     * Transforms HTTP input value to a SQL-safe typed value for database write.
     *
     * Called during CREATE and UPDATE operations to sanitize, cast, and
     * validate the incoming HTTP request input before it reaches PDO.
     * MUST return a value safe for use in a prepared statement parameter.
     *
     * @param mixed         $inputValue Raw input value from HTTP request.
     * @param FieldMetadata $field      Field metadata providing context and rules.
     * @return mixed SQL-safe typed value ready for PDO binding.
     */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed;
}
