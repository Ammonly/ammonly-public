<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * UiType Transformer Pipeline.
 *
 * Registry and resolver for all registered UiType transformers.
 * Registered as a singleton in the Yii3 DI Container via engine.php config.
 * Resolves the correct transformer for a given field by iterating through
 * all registered transformers and calling supports().
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class UiTypeTransformerPipeline
{
    /**
     * UiTypeTransformerPipeline constructor.
     *
     * @param array<int, UiTypeTransformerInterface> $transformers All registered transformers.
     */
    public function __construct(private readonly array $transformers)
    {
    }

    /**
     * Transforms a raw database value to a display string using the matching transformer.
     *
     * Falls back to HTML-escaped string if no transformer supports the UiType.
     *
     * @param mixed         $rawValue Raw value from the database result row.
     * @param FieldMetadata $field    Field metadata including the uitypeName.
     * @return string HTML-safe display string for rendering.
     */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $transformer = $this->resolve($field->uitypeName);

        if ($transformer === null) {
            return $rawValue === null ? '' : (string) $rawValue;
        }

        return $transformer->transformRead($rawValue, $field);
    }

    /**
     * Transforms HTTP input to a SQL-safe typed value using the matching transformer.
     *
     * Falls back to null if no transformer supports the UiType.
     *
     * @param mixed         $inputValue Raw HTTP input value.
     * @param FieldMetadata $field      Field metadata including the uitypeName.
     * @return mixed SQL-safe typed value for PDO binding.
     */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $transformer = $this->resolve($field->uitypeName);

        return $transformer !== null ? $transformer->transformWrite($inputValue, $field) : $inputValue;
    }

    /**
     * Checks whether a dedicated UiType transformer is registered for the given UiType name.
     */
    public function hasTransformer(string $uitypeName): bool
    {
        return $this->resolve($uitypeName) !== null;
    }

    /**
     * Resolves the first transformer that supports the given UiType name.
     *
     * @param string $uitypeName The UiType machine name to resolve.
     * @return UiTypeTransformerInterface|null The matching transformer or null.
     */
    private function resolve(string $uitypeName): ?UiTypeTransformerInterface
    {
        return array_find(
            $this->transformers,
            static fn(UiTypeTransformerInterface $transformer): bool => $transformer->supports($uitypeName)
        );
    }
}
