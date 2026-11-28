<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * URL / Website Input UiType Transformer.
 *
 * Handles UiType: url_input (URL validation, protocol normalization, safe link formatting).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class UrlInputTransformer extends AbstractStringTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'url_input' || $uitypeName === 'url' || $uitypeName === 'website';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $raw = is_scalar($inputValue) ? trim((string) $inputValue) : '';
        if ($raw === '') {
            return null;
        }

        if (
            !str_contains($raw, '..')
            && preg_match('#^/(?:assets|uploads|shop)/[a-zA-Z0-9_\-./]+$#', $raw) === 1
        ) {
            return $raw;
        }

        $url = preg_match('#^https?://#i', $raw) ? $raw : 'https://' . $raw;
        $validated = filter_var($url, FILTER_VALIDATE_URL);

        return $validated !== false ? $validated : null;
    }
}
