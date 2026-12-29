<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Reads the document language and title a rendered source page already declares (`<html lang>`, `<title>`).
 *
 * The PDF assembler wraps the source in its own document, so without this the PDF metadata fell back to the
 * configured defaults (`en`, "Document") even for a Polish invoice that declared `lang="pl"` and its own title.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Driver
 */
final readonly class PdfSourceDocumentMeta
{
    private const int MAX_TITLE_LENGTH = 300;

    /** @return array{lang: ?string, title: ?string} */
    public static function fromHtml(string $html): array
    {
        $lang = preg_match('/<html\b[^>]*?\blang\s*=\s*["\']([^"\']*)["\']/i', $html, $m) === 1 ? trim($m[1]) : '';
        $title = preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $t) === 1
            ? trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($t[1]), ENT_QUOTES, 'UTF-8')))
            : '';

        return [
            'lang' => $lang !== '' ? $lang : null,
            'title' => $title !== '' ? mb_substr($title, 0, self::MAX_TITLE_LENGTH) : null,
        ];
    }

    /** Returns the first candidate that is a non-blank scalar, trimmed. */
    public static function firstFilled(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return null;
    }
}
