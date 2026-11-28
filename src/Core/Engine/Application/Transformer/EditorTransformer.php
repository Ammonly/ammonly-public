<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Rich Text & Fullscreen WYSIWYG Editor UiType Transformer.
 *
 * Handles UiTypes: editor_fullscreen, rich_editor, wysiwyg, editor (1019).
 * - Read: Returns safely sanitized HTML for presentation.
 * - Write: Sanitizes rich-text input through Symfony HTML Sanitizer, stripping unsafe scripts,
 *          embedded objects, and inline malicious handlers while preserving safe semantic tags.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final readonly class EditorTransformer implements UiTypeTransformerInterface
{
    /** @var string[] Supported UiType aliases. */
    private const array SUPPORTED = [
        'editor_fullscreen',
        'rich_editor',
        'wysiwyg',
        'editor',
        'zen_editor',
        '1019',
    ];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        return HtmlSanitizerService::sanitizeRichText((string) $rawValue);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $sanitized = HtmlSanitizerService::sanitizeRichText((string) $inputValue);
        $trimmed = trim($sanitized);
        $normalized = str_replace(['<br />', '<br/>'], '<br>', $trimmed);

        if ($normalized === '' || $normalized === '<p></p>' || $normalized === '<p><br></p>') {
            return null;
        }

        return $sanitized;
    }
}
