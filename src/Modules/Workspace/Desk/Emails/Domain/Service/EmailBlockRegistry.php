<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Registry for Email Template Block Definitions.
 *
 * Exclusively defines block types with the "email_" prefix tailored for email clients.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Service
 */
final class EmailBlockRegistry
{
    private const string PRIMARY_ACCENT_COLOR = '#206bc4';
    private const string COLOR_DARK_TEXT = '#1e293b';
    private const string COLOR_MUTED_TEXT = '#334155';
    private const string COLOR_WHITE = '#ffffff';
    private const string COLOR_CALLOUT_BG = '#f0f6fc';
    private const string COLOR_BORDER = '#e2e8f0';
    private const string PLACEHOLDER_RESET_URL = '{{ reset_url }}';
    private const string COMPANY_AMMONLY_PLATFORM = 'Ammonly Platform';

    /** @var array<string, array<string, mixed>> Immutable email block catalog stored in OPcache SHM. */
    private const array DEFINITIONS = [
        'email_preheader' => [
            'type'        => 'email_preheader',
            'label'       => 'Preheader (Preview Text)',
            'icon'        => 'bi bi-eye',
            'category'    => 'header',
            'description' => 'Hidden snippet text shown next to subject line in inbox',
            'defaultProps' => [
                'text' => 'Important message from the Ammonly system...',
            ],
        ],
        'email_header_logo' => [
            'type'        => 'email_header_logo',
            'label'       => 'Logo & Branding',
            'icon'        => 'bi bi-image',
            'category'    => 'header',
            'description' => 'Branded header with application name and logo',
            'defaultProps' => [
                'logo_url' => '',
                'app_name' => 'Ammonly',
                'align'    => 'center',
            ],
        ],
        'email_heading' => [
            'type'        => 'email_heading',
            'label'       => 'Heading',
            'icon'        => 'bi bi-type-h1',
            'category'    => 'content',
            'description' => 'Main headline title with email-safe typography',
            'defaultProps' => [
                'text'        => 'Password Reset',
                'level'       => 'h2',
                'align'       => 'left',
                'color'       => self::COLOR_DARK_TEXT,
            ],
        ],
        'email_paragraph' => [
            'type'        => 'email_paragraph',
            'label'       => 'Text Content (Paragraph)',
            'icon'        => 'bi bi-text-paragraph',
            'category'    => 'content',
            'description' => 'Multi-line formatted text content with placeholders',
            'defaultProps' => [
                'content' => 'We received a request to reset the password for your account.',
                'align'   => 'left',
                'color'   => self::COLOR_MUTED_TEXT,
            ],
        ],
        'email_cta_button' => [
            'type'        => 'email_cta_button',
            'label'       => 'Action Button (CTA)',
            'icon'        => 'bi bi-cursor',
            'category'    => 'action',
            'description' => 'Bulletproof button with link, compatible with Outlook and mobile',
            'defaultProps' => [
                'text'             => 'Reset Password',
                'url'              => self::PLACEHOLDER_RESET_URL,
                'align'            => 'center',
                'background_color' => self::PRIMARY_ACCENT_COLOR,
                'text_color'       => self::COLOR_WHITE,
                'border_radius'    => '6px',
            ],
        ],
        'email_callout_box' => [
            'type'        => 'email_callout_box',
            'label'       => 'Callout Box',
            'icon'        => 'bi bi-info-circle',
            'category'    => 'content',
            'description' => 'Notice box with background tint and accent border',
            'defaultProps' => [
                'title'            => 'Important Notice',
                'content'          => 'This link is valid for {{ token_lifetime_minutes }} minutes.',
                'box_type'         => 'info',
                'background_color' => self::COLOR_CALLOUT_BG,
                'border_color'     => self::PRIMARY_ACCENT_COLOR,
            ],
        ],
        'email_divider' => [
            'type'        => 'email_divider',
            'label'       => 'Divider Line',
            'icon'        => 'bi bi-hr',
            'category'    => 'layout',
            'description' => 'Subtle horizontal rule dividing email sections',
            'defaultProps' => [
                'color'  => self::COLOR_BORDER,
                'margin' => '20px',
            ],
        ],
        'email_key_value_list' => [
            'type'        => 'email_key_value_list',
            'label'       => 'Parameter List (Key-Value)',
            'icon'        => 'bi bi-list-ul',
            'category'    => 'content',
            'description' => 'Clean two-column table for metadata and parameters',
            'defaultProps' => [
                'items' => [
                    ['label' => 'User', 'value' => '{{ user_name }}'],
                    ['label' => 'IP Address', 'value' => '{{ ip_address }}'],
                    ['label' => 'Valid Until', 'value' => '{{ expires_at }} UTC'],
                ],
            ],
        ],
        'email_spacer' => [
            'type'        => 'email_spacer',
            'label'       => 'Vertical Spacer',
            'icon'        => 'bi bi-distribute-vertical',
            'category'    => 'layout',
            'description' => 'Vertical spacing between blocks for aesthetic whitespace',
            'defaultProps' => [
                'height' => '24px',
            ],
        ],
        'email_footer_unsubscribe' => [
            'type'        => 'email_footer_unsubscribe',
            'label'       => 'Email Footer',
            'icon'        => 'bi bi-file-text',
            'category'    => 'footer',
            'description' => 'Legal footer with sender details, copyright, and security info',
            'defaultProps' => [
                'company_name' => self::COMPANY_AMMONLY_PLATFORM,
                'notice_text'  => 'Automatically generated message. If you did not request a reset, please ignore it.',
            ],
        ],
    ];

    /** @return array<string, array<string, mixed>> */
    public static function getAll(): array
    {
        return self::DEFINITIONS;
    }

    public static function has(string $type): bool
    {
        return isset(self::DEFINITIONS[$type]);
    }

    /** @return array<string, mixed>|null */
    public static function get(string $type): ?array
    {
        return self::DEFINITIONS[$type] ?? null;
    }

    /**
     * @param array{
     *     preheader: string,
     *     heading: string,
     *     paragraph: string,
     *     cta: string,
     *     callout_title: string,
     *     callout_content: string,
     *     footer_notice: string
     * } $texts
     * @return list<array<string, mixed>>
     */
    private static function buildPasswordResetBlocks(array $texts): array
    {
        return [
            [
                'id'    => 'eml_preheader',
                'type'  => 'email_preheader',
                'sort'  => 0,
                'props' => [
                    'text' => $texts['preheader'],
                ],
            ],
            [
                'id'    => 'eml_header',
                'type'  => 'email_header_logo',
                'sort'  => 10,
                'props' => [
                    'app_name' => 'Ammonly',
                    'align'    => 'center',
                ],
            ],
            [
                'id'    => 'eml_heading',
                'type'  => 'email_heading',
                'sort'  => 20,
                'props' => [
                    'text'  => $texts['heading'],
                    'level' => 'h2',
                    'align' => 'left',
                    'color' => self::COLOR_DARK_TEXT,
                ],
            ],
            [
                'id'    => 'eml_paragraph',
                'type'  => 'email_paragraph',
                'sort'  => 30,
                'props' => [
                    'content' => $texts['paragraph'],
                    'align'   => 'left',
                    'color'   => self::COLOR_MUTED_TEXT,
                ],
            ],
            [
                'id'    => 'eml_cta',
                'type'  => 'email_cta_button',
                'sort'  => 40,
                'props' => [
                    'text'             => $texts['cta'],
                    'url'              => self::PLACEHOLDER_RESET_URL,
                    'align'            => 'center',
                    'background_color' => self::PRIMARY_ACCENT_COLOR,
                    'text_color'       => self::COLOR_WHITE,
                    'border_radius'    => '6px',
                ],
            ],
            [
                'id'    => 'eml_callout',
                'type'  => 'email_callout_box',
                'sort'  => 50,
                'props' => [
                    'title'            => $texts['callout_title'],
                    'content'          => $texts['callout_content'],
                    'box_type'         => 'info',
                    'background_color' => self::COLOR_CALLOUT_BG,
                    'border_color'     => self::PRIMARY_ACCENT_COLOR,
                ],
            ],
            [
                'id'    => 'eml_divider',
                'type'  => 'email_divider',
                'sort'  => 60,
                'props' => [
                    'color'  => self::COLOR_BORDER,
                    'margin' => '24px',
                ],
            ],
            [
                'id'    => 'eml_footer',
                'type'  => 'email_footer_unsubscribe',
                'sort'  => 70,
                'props' => [
                    'company_name' => self::COMPANY_AMMONLY_PLATFORM,
                    'notice_text'  => $texts['footer_notice'],
                ],
            ],
        ];
    }

    /**
     * Returns default blocks for English password reset email.
     *
     * @return list<array<string, mixed>>
     */
    private static function getPasswordResetEnBlocks(): array
    {
        return self::buildPasswordResetBlocks([
            'preheader'       => 'Password reset instructions for Ammonly',
            'heading'         => 'Reset Your Password',
            'paragraph'       => 'Hello {{ user_name }},<br><br>'
                . 'We received a request to reset the password for your account in {{ app_name }}. '
                . 'To set a new password, click the button below:',
            'cta'             => 'Reset Password',
            'callout_title'   => 'Security Notice',
            'callout_content' => 'This link is valid for {{ token_lifetime_minutes }} minutes '
                . '(until {{ expires_at }} UTC). After this time it will expire and a new '
                . 'request will be required.',
            'footer_notice'   => 'If you did not request a password reset, you can safely ignore this '
                . 'email — your current password remains unchanged.',
        ]);
    }

    /**
     * Returns default blocks for Polish password reset email.
     *
     * @return list<array<string, mixed>>
     */
    private static function getPasswordResetPlBlocks(): array
    {
        return self::buildPasswordResetBlocks([
            'preheader'       => 'Password reset instructions for Ammonly',
            'heading'         => 'Reset Your Password',
            'paragraph'       => 'Hello {{ user_name }},<br><br>'
                . 'We received a request to reset the password for your account in {{ app_name }}. '
                . 'To set a new password, click the button below:',
            'cta'             => 'Set New Password',
            'callout_title'   => 'Security Notice',
            'callout_content' => 'This link is active for {{ token_lifetime_minutes }} minutes '
                . '(until {{ expires_at }} UTC). After this time it will expire and a new '
                . 'password reset request will be required.',
            'footer_notice'   => 'If you did not request a password reset, you can safely ignore this '
                . 'email — your current password remains unchanged.',
        ]);
    }

    /**
     * Generates default blocks for a password reset email.
     *
     * @param string $lang Target ISO language code ('pl' or 'en').
     * @return array<int, array<string, mixed>>
     */
    public static function getPasswordResetDefaultBlocks(string $lang = 'pl'): array
    {
        return strtolower($lang) === 'en'
            ? self::getPasswordResetEnBlocks()
            : self::getPasswordResetPlBlocks();
    }
}
