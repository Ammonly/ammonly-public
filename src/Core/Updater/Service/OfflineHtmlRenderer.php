<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Zero-dependency responsive HTML 503 renderer for atomic updates and administrative Offline Mode.
 *
 * Supports automatic Dark/Light scheme (`prefers-color-scheme`), strict UTF-8 entity escaping,
 * and catalog-backed (`pl` / `en`) localization without requiring database or Twig availability.
 *
 * @package App\Core\Updater\Service
 */
final readonly class OfflineHtmlRenderer
{
    public static function renderSystemUpdating(string $targetVersion, int $retryAfter): string
    {
        $safeVer = self::esc($targetVersion);
        $safeRetry = max(5, $retryAfter);
        $heading = 'System Update in Progress';
        $body = 'Applying platform update (v' . $safeVer . '). Please refresh in a few seconds.';
        $hint = 'Automatic retry hint: ' . $safeRetry . 's';

        return self::renderDocument('en', $heading, $body, $hint, 'UPDATER_LOCK');
    }

    public static function renderOfflineMode(string $locale, string $customMessage, int $retryAfter): string
    {
        $isPolish = str_starts_with(strtolower(trim($locale)), 'pl');
        $lang = $isPolish ? 'pl' : 'en';
        $safeRetry = max(5, $retryAfter);
        $catalog = self::loadOfflineCatalog($lang);

        $heading = $catalog['app.offline_mode_heading'] ?? 'Scheduled Maintenance in Progress';
        $defaultBody = $catalog['app.offline_mode_default_body']
            ?? 'This service is temporarily offline for scheduled maintenance. Please check back shortly.';
        $hintTpl = $catalog['app.offline_mode_retry_hint'] ?? 'Recommended retry interval: %ds';

        $trimmedCustom = trim($customMessage);
        $body = $trimmedCustom !== '' ? self::esc($trimmedCustom) : self::esc($defaultBody);
        $hint = sprintf($hintTpl, $safeRetry);

        return self::renderDocument($lang, $heading, $body, $hint, 'SYSTEM_OFFLINE');
    }

    /**
     * @return array<string, string>
     */
    private static function loadOfflineCatalog(string $lang): array
    {
        $safeLang = $lang === 'pl' ? 'pl' : 'en';
        $file = dirname(__DIR__, 4) . '/resources/translations/' . $safeLang . '/app_part18.php';
        if (is_link($file) || !is_file($file)) {
            return [];
        }

        /** @var mixed $loaded */
        $loaded = (static fn(string $path): mixed => include $path)($file);
        if (!is_array($loaded)) {
            return [];
        }

        $strings = [];
        foreach ($loaded as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $strings[$k] = $v;
            }
        }

        return $strings;
    }

    private static function renderDocument(
        string $lang,
        string $heading,
        string $bodyHtmlSafe,
        string $hint,
        string $statusBadge,
    ): string {
        $safeLang = self::esc($lang);
        $safeHeading = self::esc($heading);
        $safeHint = self::esc($hint);
        $safeBadge = self::esc($statusBadge);

        return '<!DOCTYPE html><html lang="' . $safeLang . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,noarchive">'
            . '<title>' . $safeHeading . '</title>'
            . '<style>'
            . ':root{color-scheme:light dark;--bg:#f6f8fb;--card:#ffffff;--fg:#182433;--muted:#5a6978;'
            . '--bd:#e6e9ef;--pill-bg:#fff8eb;--pill-fg:#9a6700}'
            . '@media(prefers-color-scheme:dark){:root{--bg:#0b111b;--card:#131c2b;--fg:#f1f5f9;'
            . '--muted:#94a3b8;--bd:#1e293b;--pill-bg:#332407;--pill-fg:#fbbf24}}'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;'
            . 'justify-content:center;padding:24px;background:var(--bg);color:var(--fg);'
            . 'font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.5}'
            . 'main{max-width:520px;width:100%;background:var(--card);border:1px solid var(--bd);'
            . 'border-radius:16px;padding:32px;box-shadow:0 10px 30px rgba(0,0,0,.06)}'
            . '.badge{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12px;'
            . 'font-weight:600;background:var(--pill-bg);color:var(--pill-fg);margin-bottom:16px}'
            . 'h1{margin:0 0 12px;font-size:24px;line-height:1.25}'
            . 'p{margin:0 0 16px;color:var(--muted);font-size:15px}'
            . '.meta{margin:0;padding-top:14px;border-top:1px solid var(--bd);font-size:13px;color:var(--muted)}'
            . '</style></head><body><main role="main">'
            . '<span class="badge">HTTP 503 &middot; ' . $safeBadge . '</span>'
            . '<h1>' . $safeHeading . '</h1>'
            . '<p>' . $bodyHtmlSafe . '</p>'
            . '<p class="meta">' . $safeHint . '</p>'
            . '</main></body></html>';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
