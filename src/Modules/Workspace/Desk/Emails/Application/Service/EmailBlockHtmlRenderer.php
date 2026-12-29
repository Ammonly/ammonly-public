<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\EmailBlock;

/**
 * Dedicated HTML snippet renderer for email block components.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final class EmailBlockHtmlRenderer
{
    public const string FONT_FAMILY =
        "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    private const string TABLE_OPEN_ATTR =
        '<table role="presentation" width="100%%" border="0" cellpadding="0" cellspacing="0" ';
    private const string TABLE_ROW_OPEN_TD =
        '<table role="presentation" width="100%%" border="0" cellpadding="0" cellspacing="0"><tr><td ';

    /**
     * Compiles an individual email block to HTML snippet.
     *
     * @param EmailBlock $block The email block domain aggregate.
     * @return string Rendered HTML table snippet.
     */
    public function renderBlock(EmailBlock $block): string
    {
        return match ($block->type) {
            'email_preheader'          => $this->renderPreheader($block),
            'email_header_logo'        => $this->renderHeaderLogo($block),
            'email_heading'            => $this->renderHeading($block),
            'email_paragraph'          => $this->renderParagraph($block),
            'email_cta_button'         => $this->renderCtaButton($block),
            'email_callout_box'        => $this->renderCalloutBox($block),
            'email_divider'            => $this->renderDivider($block),
            'email_key_value_list'     => $this->renderKeyValueList($block),
            'email_spacer'             => $this->renderSpacer($block),
            'email_footer_unsubscribe' => $this->renderFooter($block),
            default                    => $this->renderParagraph($block),
        };
    }

    private function renderPreheader(EmailBlock $block): string
    {
        $text = htmlspecialchars((string)($block->props['text'] ?? ''), ENT_QUOTES, 'UTF-8');
        if ($text === '') {
            return '';
        }

        return '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;'
            . 'opacity:0;overflow:hidden;mso-hide:all;">'
            . $text
            . '</div>' . "\n";
    }

    private function renderHeaderLogo(EmailBlock $block): string
    {
        $appName = htmlspecialchars((string)($block->props['app_name'] ?? 'Ammonly'), ENT_QUOTES, 'UTF-8');
        $logoUrl = $this->sanitizeUrl((string)($block->props['logo_url'] ?? ''));
        $align = htmlspecialchars((string)($block->props['align'] ?? 'center'), ENT_QUOTES, 'UTF-8');

        $content = $logoUrl !== ''
            ? sprintf(
                '<img src="%s" alt="%s" style="max-height:40px;height:auto;display:inline-block;" />',
                $logoUrl,
                $appName
            )
            : sprintf(
                '<span style="font-family:%s;font-size:20px;font-weight:700;color:#0f172a;">%s</span>',
                self::FONT_FAMILY,
                $appName
            );

        return sprintf(
            self::TABLE_OPEN_ATTR
            . 'style="margin-bottom:24px;"><tr><td align="%s" style="padding:16px 0;">%s</td></tr></table>' . "\n",
            $align,
            $content
        );
    }

    private function renderHeading(EmailBlock $block): string
    {
        $text = htmlspecialchars((string)($block->props['text'] ?? 'Heading'), ENT_QUOTES, 'UTF-8');
        $color = htmlspecialchars((string)($block->props['color'] ?? '#0f172a'), ENT_QUOTES, 'UTF-8');
        $align = htmlspecialchars((string)($block->props['align'] ?? 'left'), ENT_QUOTES, 'UTF-8');
        $level = (string)($block->props['level'] ?? 'h2');
        $fontSize = match ($level) {
            'h1' => '26px',
            'h3' => '18px',
            default => '22px',
        };

        return sprintf(
            self::TABLE_ROW_OPEN_TD
            . 'align="%s" style="padding:0 0 12px 0;"><h2 style="font-family:%s;font-size:%s;font-weight:700;'
            . 'line-height:1.3;color:%s;margin:0;">%s</h2></td></tr></table>' . "\n",
            $align,
            self::FONT_FAMILY,
            $fontSize,
            $color,
            $text
        );
    }

    private function renderParagraph(EmailBlock $block): string
    {
        $content = HtmlSanitizerService::sanitizeRichText((string)($block->props['content'] ?? ''));
        $color = htmlspecialchars((string)($block->props['color'] ?? '#334155'), ENT_QUOTES, 'UTF-8');
        $align = htmlspecialchars((string)($block->props['align'] ?? 'left'), ENT_QUOTES, 'UTF-8');

        return sprintf(
            self::TABLE_ROW_OPEN_TD
            . 'align="%s" style="padding:0 0 16px 0;font-family:%s;font-size:15px;line-height:1.6;'
            . 'color:%s;">%s</td></tr></table>' . "\n",
            $align,
            self::FONT_FAMILY,
            $color,
            $content
        );
    }

    private function renderCtaButton(EmailBlock $block): string
    {
        $text = htmlspecialchars((string)($block->props['text'] ?? 'Reset Password'), ENT_QUOTES, 'UTF-8');
        $url = $this->sanitizeUrl((string)($block->props['url'] ?? '{{ reset_url }}'));
        if ($url === '') {
            $url = '#';
        }
        $align = htmlspecialchars((string)($block->props['align'] ?? 'center'), ENT_QUOTES, 'UTF-8');
        $bg = htmlspecialchars((string)($block->props['background_color'] ?? '#206bc4'), ENT_QUOTES, 'UTF-8');
        $color = htmlspecialchars((string)($block->props['text_color'] ?? '#ffffff'), ENT_QUOTES, 'UTF-8');
        $radius = htmlspecialchars((string)($block->props['border_radius'] ?? '6px'), ENT_QUOTES, 'UTF-8');

        return sprintf(
            self::TABLE_OPEN_ATTR
            . 'style="margin:20px 0;"><tr><td align="%s"><table role="presentation" border="0" cellpadding="0" '
            . 'cellspacing="0"><tr><td align="center" bgcolor="%s" style="border-radius:%s;">'
            . '<a href="%s" target="_blank" style="display:inline-block;padding:12px 28px;font-family:%s;'
            . 'font-size:15px;font-weight:600;color:%s;text-decoration:none;border-radius:%s;">%s</a>'
            . '</td></tr></table></td></tr></table>' . "\n",
            $align,
            $bg,
            $radius,
            $url,
            self::FONT_FAMILY,
            $color,
            $radius,
            $text
        );
    }

    private function renderCalloutBox(EmailBlock $block): string
    {
        $title = htmlspecialchars((string)($block->props['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $content = HtmlSanitizerService::sanitizeRichText((string)($block->props['content'] ?? ''));
        $bg = htmlspecialchars((string)($block->props['background_color'] ?? '#f0f6fc'), ENT_QUOTES, 'UTF-8');
        $border = htmlspecialchars((string)($block->props['border_color'] ?? '#206bc4'), ENT_QUOTES, 'UTF-8');

        $titleHtml = $title !== ''
            ? sprintf('<div style="font-weight:700;margin-bottom:6px;color:#0f172a;">%s</div>', $title)
            : '';

        return sprintf(
            self::TABLE_OPEN_ATTR
            . 'style="margin:16px 0;"><tr><td bgcolor="%s" style="padding:14px 18px;border-left:4px solid %s;'
            . 'border-radius:4px;font-family:%s;font-size:14px;line-height:1.5;color:#334155;">%s%s</td></tr>'
            . '</table>' . "\n",
            $bg,
            $border,
            self::FONT_FAMILY,
            $titleHtml,
            $content
        );
    }

    private function renderDivider(EmailBlock $block): string
    {
        $color = htmlspecialchars((string)($block->props['color'] ?? '#e2e8f0'), ENT_QUOTES, 'UTF-8');
        $margin = htmlspecialchars((string)($block->props['margin'] ?? '20px'), ENT_QUOTES, 'UTF-8');

        return sprintf(
            self::TABLE_ROW_OPEN_TD
            . 'style="padding:%s 0;"><div style="height:1px;background-color:%s;font-size:0;line-height:0;">'
            . '</div></td></tr></table>' . "\n",
            $margin,
            $color
        );
    }

    private function renderKeyValueList(EmailBlock $block): string
    {
        $items = $block->props['items'] ?? [];
        if (!is_array($items) || $items === []) {
            return '';
        }

        $rows = '';
        foreach ($items as $item) {
            if (is_array($item)) {
                $lbl = htmlspecialchars((string)($item['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                $val = htmlspecialchars((string)($item['value'] ?? ''), ENT_QUOTES, 'UTF-8');
                $rows .= sprintf(
                    '<tr><td width="35%%" style="padding:6px 0;font-weight:600;color:#64748b;">%s:</td>'
                    . '<td width="65%%" style="padding:6px 0;color:#0f172a;">%s</td></tr>',
                    $lbl,
                    $val
                );
            }
        }

        return sprintf(
            self::TABLE_OPEN_ATTR
            . 'style="margin:12px 0;font-family:%s;font-size:14px;">%s</table>' . "\n",
            self::FONT_FAMILY,
            $rows
        );
    }

    private function renderSpacer(EmailBlock $block): string
    {
        $height = (int)($block->props['height'] ?? 24);
        if ($height < 4) {
            $height = 24;
        }

        return sprintf(
            self::TABLE_ROW_OPEN_TD
            . 'height="%d" style="font-size:0;line-height:0;">&nbsp;</td></tr></table>' . "\n",
            $height
        );
    }

    private function renderFooter(EmailBlock $block): string
    {
        $company = htmlspecialchars((string)($block->props['company_name'] ?? 'Ammonly'), ENT_QUOTES, 'UTF-8');
        $notice = HtmlSanitizerService::sanitizeRichText((string)($block->props['notice_text'] ?? ''));

        return sprintf(
            self::TABLE_OPEN_ATTR
            . 'style="margin-top:24px;border-top:1px solid #e2e8f0;"><tr><td align="center" style="padding:20px 0 0 0;'
            . 'font-family:%s;font-size:12px;line-height:1.5;color:#64748b;"><p style="margin:0 0 6px 0;'
            . 'font-weight:600;">%s</p><p style="margin:0;">%s</p></td></tr></table>' . "\n",
            self::FONT_FAMILY,
            $company,
            $notice
        );
    }

    private function sanitizeUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return '';
        }

        if (str_starts_with($trimmed, '{{') && str_ends_with($trimmed, '}}')) {
            return htmlspecialchars($trimmed, ENT_QUOTES, 'UTF-8');
        }

        $normalized = preg_replace('/[\x00-\x20]+/', '', strtolower($trimmed)) ?? '';
        $isDangerous = str_starts_with($normalized, 'javascript:')
            || str_starts_with($normalized, 'data:')
            || str_starts_with($normalized, 'vbscript:');

        return $isDangerous ? '' : htmlspecialchars($trimmed, ENT_QUOTES, 'UTF-8');
    }
}
