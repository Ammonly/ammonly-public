<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Twig\Sandbox\SecurityPolicy;

/**
 * Builds the strict Twig sandbox security policy for user-authored PDF and e-mail templates.
 *
 * User-authored templates are untrusted input. Without a sandbox, Twig core filters such as
 * `map`, `filter`, `reduce` and `sort` accept arbitrary PHP callable strings, enabling Server-Side
 * Template Injection (SSTI) and remote code execution. This policy whitelists only presentation
 * tags, filters and functions; object method and property access is denied entirely.
 * The `raw` filter is excluded so record data never bypasses auto-escaping, and internal cost/margin
 * table helpers (`related_table_internal`) are excluded unless explicitly authorized.
 *
 * @package App\Core\Template\Application\Service
 */
final class TemplateSandboxPolicyFactory
{
    /** @var list<string> Control-flow and type definition tags permitted in templates. */
    public const array ALLOWED_TAGS = ['if', 'for', 'set', 'apply', 'verbatim', 'types'];

    /** @var list<string> Presentation filters permitted in templates (core and template extension). */
    public const array ALLOWED_FILTERS = [
        'abs', 'batch', 'capitalize', 'column', 'date', 'date_modify', 'default', 'e', 'escape',
        'filter', 'first', 'format', 'join', 'json_encode', 'keys', 'last', 'length', 'lower', 'map',
        'merge', 'nl2br', 'number_format', 'reduce', 'replace', 'reverse', 'round', 'slice', 'sort',
        'split', 'striptags', 'title', 'trim', 'upper', 'url_encode',
        'format_currency', 'format_date', 'format_datetime', 'safe_media_url', 'sanitize_rich_text', 't',
    ];

    /** @var list<string> Public/external template functions permitted by default. */
    public const array ALLOWED_FUNCTIONS = [
        'attribute', 'cycle', 'date', 'max', 'min', 'range',
        'bank_transfer_qr', 'barcode', 'chart_sparkline', 'company_logo', 'field_label', 'page_break',
        'qr_code', 'related_table', 'render_component', 'status_badge', 't',
        'verification_badge',
    ];

    /** @var list<string> Privileged internal-template functions permitted only with explicit authorization. */
    public const array INTERNAL_ONLY_FUNCTIONS = [
        'related_table_internal',
    ];

    /**
     * Creates the sandbox security policy with zero object method and property access.
     *
     * @param bool $allowInternalTables True only for explicitly authorized internal templates.
     * @return SecurityPolicy Configured Twig sandbox policy.
     */
    public static function create(bool $allowInternalTables = false): SecurityPolicy
    {
        $functions = $allowInternalTables
            ? array_merge(self::ALLOWED_FUNCTIONS, self::INTERNAL_ONLY_FUNCTIONS)
            : self::ALLOWED_FUNCTIONS;

        return new SecurityPolicy(
            self::ALLOWED_TAGS,
            self::ALLOWED_FILTERS,
            [],
            [],
            $functions
        );
    }
}
