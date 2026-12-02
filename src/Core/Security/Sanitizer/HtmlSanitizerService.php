<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Enterprise HTML Sanitizer Service.
 *
 * Implements strict OWASP ASVS 5.0 sanitization against Cross-Site Scripting (XSS),
 * Mutation XSS (mXSS), remote email tracking beacons, and Reverse Tabnabbing using
 * Symfony HTML Sanitizer LibXML DOM AST policies.
 *
 * @package App\Core\Security\Sanitizer
 */
final class HtmlSanitizerService implements ResettableCacheInterface
{
    /** @var list<string> Active, executable, or foreign-namespace tags dropped with all descendants. */
    private const array DANGEROUS_DROP_ELEMENTS = [
        'script', 'style', 'iframe', 'object', 'embed', 'meta',
        'base', 'svg', 'math', 'template', 'noscript', 'applet', 'form',
    ];

    /** @var list<string> Benign formatting/layout wrappers stripped to retain inner text (`Block` action). */
    private const array BLOCK_WRAPPER_ELEMENTS = [
        'font', 'center', 'big', 'strike', 'tt', 'nobr',
        'section', 'article', 'aside', 'header', 'footer', 'main', 'figure', 'figcaption',
    ];

    private const array TABLE_CELL_ATTRS = ['class', 'style', 'width', 'colspan', 'rowspan', 'align', 'valign'];

    private static ?HtmlSanitizer $richTextSanitizer = null;
    private static ?HtmlSanitizer $emailAllowedSanitizer = null;
    private static ?HtmlSanitizer $emailBlockedSanitizer = null;

    public static function resetMemoryState(): void
    {
        self::$richTextSanitizer = null;
        self::$emailAllowedSanitizer = null;
        self::$emailBlockedSanitizer = null;
    }

    /**
     * Sanitizes untrusted rich-text HTML (UiType: editor / rich_text).
     *
     * @param string $untrustedHtml Raw user-supplied HTML.
     * @return string Sanitized and safe HTML string.
     */
    public static function sanitize(string $untrustedHtml): string
    {
        if ($untrustedHtml === '') {
            return '';
        }

        return self::getRichTextSanitizer()->sanitize($untrustedHtml);
    }

    /**
     * Sanitizes untrusted rich-text HTML for WYSIWYG editor UiTypes.
     *
     * @param string $untrustedHtml Raw user-supplied HTML.
     * @return string Sanitized and safe HTML string.
     */
    public static function sanitizeRichText(string $untrustedHtml): string
    {
        return self::sanitize($untrustedHtml);
    }

    /**
     * Sanitizes outgoing email HTML (compose replies, forwards, drafts, and signatures)
     * while preserving safe inline `style=""` declarations, table layout attributes, and BiDi `dir`.
     */
    public static function sanitizeOutgoingEmail(string $untrustedHtml): string
    {
        if (trim($untrustedHtml) === '') {
            return '';
        }

        return self::getEmailAllowedSanitizer()->sanitize($untrustedHtml);
    }

    /**
     * Sanitizes untrusted incoming email HTML body for safe isolated reading.
     *
     * Uses dedicated DOM AST media-scheme policies (`['data']` when remote images are blocked
     * vs `['https', 'http', 'data']` when explicitly permitted) so unquoted, protocol-relative,
     * and entity-encoded remote beacons cannot bypass regex filters.
     *
     * @param string $rawHtml           Raw email body HTML.
     * @param bool   $allowRemoteImages Whether external image links are permitted.
     * @return array{html: string, hasBlockedImages: bool} Sanitized HTML and blocked image status.
     */
    public static function sanitizeEmail(string $rawHtml, bool $allowRemoteImages = false): array
    {
        if (trim($rawHtml) === '') {
            return ['html' => '', 'hasBlockedImages' => false];
        }

        if ($allowRemoteImages) {
            return [
                'html'             => self::getEmailAllowedSanitizer()->sanitize($rawHtml),
                'hasBlockedImages' => false,
            ];
        }

        $cleanedBlocked = self::getEmailBlockedSanitizer()->sanitize($rawHtml);
        $cleanedAllowed = self::getEmailAllowedSanitizer()->sanitize($rawHtml);
        $hasBlockedImages = $cleanedBlocked !== $cleanedAllowed || self::containsBlockedRemoteReference($rawHtml);

        return [
            'html'             => $cleanedBlocked,
            'hasBlockedImages' => $hasBlockedImages,
        ];
    }

    /**
     * Sanitizes inline CSS `style` attribute values for email HTML rendering.
     */
    public static function sanitizeEmailStyleValue(string $style, bool $allowRemoteUrls): ?string
    {
        return InlineStyleSanitizer::sanitizeEmailStyle($style, $allowRemoteUrls);
    }

    private static function containsBlockedRemoteReference(string $rawHtml): bool
    {
        $decoded = html_entity_decode($rawHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $hasRemoteOrProtocolRelativeMedia = preg_match(
            '/\b(?:src|srcset|imagesrcset|background|poster|lowsrc)\s*=\s*["\']?\s*(?:https?:)?\/\//i',
            $decoded
        ) === 1;
        $hasObfuscatedStyleUrl = str_contains($decoded, '\\')
            && preg_match('/\bstyle\s*=\s*(?:"[^"]*\\\\|\'[^\']*\\\\|[^\s>"\']*\\\\)/i', $decoded) === 1;
        $hasRemoteCssImageVector = preg_match(
            '/\b(?:url|image-set|-webkit-image-set|cross-fade)\s*\([^)]*(?:https?:|\/\/)/i',
            $decoded
        ) === 1;

        return $hasRemoteOrProtocolRelativeMedia || $hasObfuscatedStyleUrl || $hasRemoteCssImageVector;
    }

    private static function getRichTextSanitizer(): HtmlSanitizer
    {
        if (self::$richTextSanitizer !== null) {
            return self::$richTextSanitizer;
        }

        $config = self::applyElementPolicies(
            (new HtmlSanitizerConfig())
                ->defaultAction(HtmlSanitizerAction::Drop)
                ->allowSafeElements()
                ->allowElement('pre', ['class', 'data-code-lang', 'data-code-title', 'data-code-prompt'])
                ->allowElement('code', ['class'])
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
                ->allowRelativeLinks(true)
                ->allowMediaSchemes(['https', 'http', 'data'])
                ->allowRelativeMedias(true)
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->forceAttribute('a', 'target', '_blank')
                ->withAttributeSanitizer(self::createRelativeUrlGuardSanitizer())
                ->withAttributeSanitizer(self::createCodeBlockAttributeSanitizer())
        );

        self::$richTextSanitizer = new HtmlSanitizer($config);

        return self::$richTextSanitizer;
    }

    private static function getEmailAllowedSanitizer(): HtmlSanitizer
    {
        if (self::$emailAllowedSanitizer !== null) {
            return self::$emailAllowedSanitizer;
        }

        $config = self::buildEmailConfig(['https', 'http', 'data'], true);
        self::$emailAllowedSanitizer = new HtmlSanitizer($config);

        return self::$emailAllowedSanitizer;
    }

    private static function getEmailBlockedSanitizer(): HtmlSanitizer
    {
        if (self::$emailBlockedSanitizer !== null) {
            return self::$emailBlockedSanitizer;
        }

        $config = self::buildEmailConfig(['data'], false);
        self::$emailBlockedSanitizer = new HtmlSanitizer($config);

        return self::$emailBlockedSanitizer;
    }

    /**
     * @param list<string> $mediaSchemes
     */
    private static function buildEmailConfig(array $mediaSchemes, bool $allowRemoteStyleUrls): HtmlSanitizerConfig
    {
        $imgAttrs = $allowRemoteStyleUrls
            ? ['src', 'srcset', 'alt', 'title', 'width', 'height', 'style']
            : ['src', 'alt', 'title', 'width', 'height', 'style'];

        return self::applyElementPolicies(
            (new HtmlSanitizerConfig())
                ->defaultAction(HtmlSanitizerAction::Drop)
                ->allowSafeElements()
                ->allowElement('table', ['class', 'style', 'width', 'border', 'cellpadding', 'cellspacing', 'dir'])
                ->allowElement('tr', ['class', 'style', 'dir'])
                ->allowElement('td', [...self::TABLE_CELL_ATTRS, 'dir'])
                ->allowElement('th', [...self::TABLE_CELL_ATTRS, 'dir'])
                ->allowElement('bdi', ['class', 'style', 'dir'])
                ->allowElement('bdo', ['class', 'style', 'dir'])
                ->allowElement('img', $imgAttrs)
                ->allowAttribute('style', '*')
                ->allowAttribute('dir', '*')
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
                ->allowMediaSchemes($mediaSchemes)
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->forceAttribute('a', 'target', '_blank')
                ->withAttributeSanitizer(self::createStyleAttributeSanitizer($allowRemoteStyleUrls))
        );
    }

    private static function createStyleAttributeSanitizer(bool $allowRemoteUrls): AttributeSanitizerInterface
    {
        return new readonly class ($allowRemoteUrls) implements AttributeSanitizerInterface {
            public function __construct(private bool $allowRemoteUrls)
            {
            }

            public function getSupportedElements(): ?array
            {
                return null;
            }

            /** @return list<string> */
            public function getSupportedAttributes(): array
            {
                return ['style'];
            }

            public function sanitizeAttribute(
                string $element,
                string $attribute,
                string $value,
                HtmlSanitizerConfig $config
            ): ?string {
                return HtmlSanitizerService::sanitizeEmailStyleValue($value, $this->allowRemoteUrls);
            }
        };
    }

    private static function createRelativeUrlGuardSanitizer(): AttributeSanitizerInterface
    {
        return new readonly class () implements AttributeSanitizerInterface {
            /** @return list<string> */
            public function getSupportedElements(): array
            {
                return ['a', 'img', 'source', 'video', 'audio'];
            }

            /** @return list<string> */
            public function getSupportedAttributes(): array
            {
                return ['href', 'src', 'srcset', 'poster'];
            }

            public function sanitizeAttribute(
                string $element,
                string $attribute,
                string $value,
                HtmlSanitizerConfig $config
            ): ?string {
                $clean = trim($value);
                if ($this->isForbiddenRelativeReference($clean)) {
                    return null;
                }
                if ($attribute === 'srcset') {
                    foreach (explode(',', $clean) as $entry) {
                        $urlPart = trim(explode(' ', trim($entry), 2)[0]);
                        if ($this->isForbiddenRelativeReference($urlPart)) {
                            return null;
                        }
                    }
                }

                return $clean;
            }

            private function isForbiddenRelativeReference(string $candidate): bool
            {
                return $candidate === ''
                    || str_starts_with($candidate, '//')
                    || str_starts_with($candidate, '/\\')
                    || str_starts_with($candidate, '\\')
                    || str_contains($candidate, '..');
            }
        };
    }

    private static function createCodeBlockAttributeSanitizer(): AttributeSanitizerInterface
    {
        return new readonly class () implements AttributeSanitizerInterface {
            /** @return list<string> */
            public function getSupportedElements(): array
            {
                return ['pre', 'code'];
            }

            /** @return list<string> */
            public function getSupportedAttributes(): array
            {
                return ['class', 'data-code-lang', 'data-code-title', 'data-code-prompt'];
            }

            public function sanitizeAttribute(
                string $element,
                string $attribute,
                string $value,
                HtmlSanitizerConfig $config
            ): ?string {
                $clean = trim($value);
                if ($clean === '') {
                    return null;
                }
                return match ($attribute) {
                    'data-code-lang' => preg_match('/^[a-z0-9_+-]{1,32}$/i', $clean) === 1
                        ? strtolower($clean) : null,
                    'data-code-prompt' => preg_match('/^[a-z0-9_>.$#-]{1,16}$/i', $clean) === 1
                        ? $clean : null,
                    'data-code-title' => preg_match('/^[\p{L}\p{N}\s._\/:+-]{1,120}$/u', $clean) === 1
                        ? $clean : null,
                    'class' => preg_match('/^[a-z0-9_\s-]{1,80}$/i', $clean) === 1
                        ? $clean : null,
                    default => null,
                };
            }
        };
    }

    private static function applyElementPolicies(HtmlSanitizerConfig $config): HtmlSanitizerConfig
    {
        foreach (self::BLOCK_WRAPPER_ELEMENTS as $wrapper) {
            $config = $config->blockElement($wrapper);
        }
        foreach (self::DANGEROUS_DROP_ELEMENTS as $element) {
            $config = $config->dropElement($element);
        }

        return $config;
    }
}
