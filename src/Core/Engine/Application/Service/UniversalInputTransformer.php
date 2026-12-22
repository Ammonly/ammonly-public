<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Application\Transformer\UiTypeTransformerPipeline;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Universal Input Transformer.
 *
 * Transforms raw input data using Axis-1 `SmartPatternEngine` normalization and `UiTypeTransformerPipeline`.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalInputTransformer
{
    private SmartPatternEngine $patternEngine;

    public function __construct(
        private UiTypeTransformerPipeline $transformers,
        ?SmartPatternEngine $patternEngine = null,
    ) {
        $this->patternEngine = $patternEngine ?? new SmartPatternEngine();
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $input
     * @return array<string, mixed>
     */
    public function transformInput(array $fields, array $input): array
    {
        $data = [];

        foreach ($fields as $field) {
            if ($field->isSystem || $field->isReadonly || $field->isVirtual()) {
                continue;
            }

            if (array_key_exists($field->fieldKey, $input)) {
                $raw = $input[$field->fieldKey];
                if ($field->inputPattern !== null && $field->inputPattern !== '') {
                    $raw = $this->patternEngine->normalizeForWrite($field->inputPattern, $raw, $input);
                }
                $data[$field->fieldKey] = $this->transformers->transformWrite($raw, $field);
            }
        }

        return $data;
    }
}
